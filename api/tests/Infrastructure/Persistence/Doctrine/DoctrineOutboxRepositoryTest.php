<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\FileDetachedEvent;
use App\Application\Event\File\StoragePurgeEvent;
use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Model\Outbox\OutboxMessageModel;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\OutboxMessageEntity;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\Uid\Uuid;

final class DoctrineOutboxRepositoryTest extends DatabaseTestCase
{
    public function testClaimLeasesRowAndIncrementsAttempts(): void
    {
        $writer = $this->bed->get(OutboxWriterInterface::class);
        $relay = $this->bed->outboxRelayRepository();
        $userId = UidUtils::nil();
        $this->bed->run(fn () => $writer->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: $userId, accountId: UidUtils::nil())));

        $now = new DateTimeImmutable();
        $leaseUntil = $now->add(new DateInterval('PT60S'));

        $claim = $this->bed->run(fn () => $relay->claimBatch($now, $leaseUntil, limit: 10, maxAttempts: 10));

        self::assertTrue(Uuid::isValid($claim->claimToken));
        self::assertSame($leaseUntil->format('Y-m-d H:i:s'), $claim->leaseUntil->format('Y-m-d H:i:s'));
        self::assertCount(1, $claim->intents);
        $intent = $claim->intents[0];
        self::assertSame(OutboxTypeEnum::UserUpdated, $intent->type);
        self::assertSame('{"userId":"'.$userId.'","accountId":"'.UidUtils::nil().'"}', $intent->payload);
        self::assertSame(1, $intent->attempts);

        $row = $this->bed->outboxRow($intent->id);
        self::assertSame(1, $row['attempts']);
        self::assertSame($leaseUntil->format('Y-m-d H:i:s'), $row['claimed_until']);
        self::assertSame($claim->claimToken, $row['claim_token']);

        $second = $this->bed->run(fn () => $relay->claimBatch($now, $leaseUntil, limit: 10, maxAttempts: 10));
        self::assertSame([], $second->intents, 'Leased row must not be claimed before the lease expires.');

        $later = $leaseUntil->add(new DateInterval('PT1S'));
        $reclaimed = $this->bed->run(fn () => $relay->claimBatch($later, $later->add(new DateInterval('PT60S')), limit: 10, maxAttempts: 10));
        self::assertCount(1, $reclaimed->intents);
        self::assertSame(2, $reclaimed->intents[0]->attempts);
        self::assertNotSame($claim->claimToken, $reclaimed->claimToken);
        self::assertSame(2, $this->bed->outboxRow($intent->id)['attempts']);
    }

    public function testClaimReturnsRawPayloadWithoutDecoding(): void
    {
        $writer = $this->bed->get(OutboxWriterInterface::class);
        $relay = $this->bed->outboxRelayRepository();
        $this->bed->run(fn () => $writer->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil())));

        $this->executeSql("UPDATE {table} SET {payload} = '{broken'", [
            '{table}' => OutboxMessageEntity::TABLE,
            '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
        ]);

        $now = new DateTimeImmutable();
        $claim = $this->bed->run(fn () => $relay->claimBatch($now, $now->add(new DateInterval('PT60S')), 10, 10));

        self::assertCount(1, $claim->intents);
        self::assertSame(OutboxTypeEnum::UserUpdated, $claim->intents[0]->type);
        self::assertSame('{broken', $claim->intents[0]->payload);
    }

    public function testMarkExhaustedDeadSkipsActivelyLeasedRows(): void
    {
        $writer = $this->bed->get(OutboxWriterInterface::class);
        $relay = $this->bed->outboxRelayRepository();
        $this->bed->run(function () use ($writer): void {
            for ($i = 0; $i < 3; ++$i) {
                $writer->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil()));
            }
        });

        $ids = $this->bed->outboxIds();
        $now = new DateTimeImmutable();
        $this->executeSql(
            'UPDATE {table} SET {attempts} = 10',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
            ],
        );
        $this->bed->updateOutboxRow($ids[0], [
            OutboxMessageEntity::COLUMN_CLAIMED_UNTIL => [$now->add(new DateInterval('PT1H')), Types::DATETIME_IMMUTABLE],
            OutboxMessageEntity::COLUMN_CLAIM_TOKEN => [UidUtils::generateString(), 'uuid'],
        ]);
        $this->bed->updateOutboxRow($ids[1], [
            OutboxMessageEntity::COLUMN_CLAIMED_UNTIL => [$now->sub(new DateInterval('PT1H')), Types::DATETIME_IMMUTABLE],
            OutboxMessageEntity::COLUMN_CLAIM_TOKEN => [UidUtils::generateString(), 'uuid'],
        ]);

        $marked = $this->bed->run(fn (): int => $relay->markExhaustedDead($now, 10));

        self::assertSame(2, $marked);
        $active = $this->bed->outboxRow($ids[0]);
        self::assertNull($active['failed_at']);
        self::assertNotNull($active['claim_token']);
        self::assertNotNull($active['claimed_until']);
        foreach ([$ids[1], $ids[2]] as $id) {
            $row = $this->bed->outboxRow($id);
            self::assertNotNull($row['failed_at']);
            self::assertSame('Outbox attempts exhausted.', $row['last_error']);
            self::assertNull($row['claim_token']);
            self::assertNull($row['claimed_until']);
        }
    }

    public function testMarkUnsupportedDeadSkipsSupportedAndLeasedRows(): void
    {
        $writer = $this->bed->get(OutboxWriterInterface::class);
        $relay = $this->bed->outboxRelayRepository();
        $this->bed->run(fn () => $writer->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil())));
        $supportedId = $this->bed->outboxIds()[0];
        $unsupportedId = $this->bed->insertRawOutboxIntent('unknown.type', '{}');
        $leasedId = $this->bed->insertRawOutboxIntent('unknown.leased', '{}');
        $now = new DateTimeImmutable();
        $leaseToken = UidUtils::generateString();
        $this->bed->updateOutboxRow($leasedId, [
            OutboxMessageEntity::COLUMN_CLAIMED_UNTIL => [$now->add(new DateInterval('PT1H')), Types::DATETIME_IMMUTABLE],
            OutboxMessageEntity::COLUMN_CLAIM_TOKEN => [$leaseToken, 'uuid'],
        ]);

        $marked = $this->bed->run(fn (): int => $relay->markUnsupportedDead($now, OutboxTypeEnum::cases()));

        self::assertSame(1, $marked);
        self::assertNull($this->bed->outboxRow($supportedId)['failed_at']);
        $unsupported = $this->bed->outboxRow($unsupportedId);
        self::assertNotNull($unsupported['failed_at']);
        self::assertSame('Unsupported outbox intent type.', $unsupported['last_error']);
        $leased = $this->bed->outboxRow($leasedId);
        self::assertNull($leased['failed_at']);
        self::assertSame($leaseToken, $leased['claim_token']);
    }

    public function testOutcomeMarksAreScopedByClaimTokenAndClearClaim(): void
    {
        $writer = $this->bed->get(OutboxWriterInterface::class);
        $relay = $this->bed->outboxRelayRepository();
        $this->bed->run(function () use ($writer): void {
            for ($i = 0; $i < 3; ++$i) {
                $writer->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil()));
            }
        });

        $now = new DateTimeImmutable();
        $claim = $this->bed->run(fn () => $relay->claimBatch($now, $now->add(new DateInterval('PT60S')), 10, 10));
        [$first, $second, $third] = array_map(static fn ($intent): string => $intent->id, $claim->intents);
        $staleToken = UidUtils::generateString();
        $availableAt = $now->add(new DateInterval('PT120S'));

        $this->bed->run(function () use ($relay, $first, $second, $third, $staleToken, $availableAt): void {
            $relay->markProcessed($first, $staleToken);
            $relay->markFailed($second, 'error', $availableAt, $staleToken);
            $relay->markDead($third, 'error', $staleToken);
        });
        foreach ([$first, $second, $third] as $id) {
            $row = $this->bed->outboxRow($id);
            self::assertNull($row['processed_at']);
            self::assertNull($row['failed_at']);
            self::assertNull($row['last_error']);
            self::assertNotNull($row['claim_token']);
        }

        $this->bed->run(function () use ($relay, $first, $second, $third, $claim, $availableAt): void {
            $relay->markProcessed($first, $claim->claimToken);
            $relay->markFailed($second, 'error', $availableAt, $claim->claimToken);
            $relay->markDead($third, 'dead error', $claim->claimToken);
        });

        $processed = $this->bed->outboxRow($first);
        self::assertNotNull($processed['processed_at']);
        self::assertNull($processed['claim_token']);
        self::assertNull($processed['claimed_until']);

        $failed = $this->bed->outboxRow($second);
        self::assertSame('error', $failed['last_error']);
        self::assertSame($availableAt->format('Y-m-d H:i:s'), $failed['available_at']);
        self::assertNull($failed['processed_at']);
        self::assertNull($failed['failed_at']);
        self::assertNull($failed['claim_token']);
        self::assertNull($failed['claimed_until']);

        $dead = $this->bed->outboxRow($third);
        self::assertSame('dead error', $dead['last_error']);
        self::assertNotNull($dead['failed_at']);
        self::assertNull($dead['processed_at']);
        self::assertNull($dead['claim_token']);
        self::assertNull($dead['claimed_until']);
    }

    public function testDeleteFinishedBeforeRespectsLimitAndBothRetentions(): void
    {
        $writer = $this->bed->get(OutboxWriterInterface::class);
        $relay = $this->bed->outboxRelayRepository();
        $this->bed->run(function () use ($writer): void {
            for ($i = 0; $i < 5; ++$i) {
                $writer->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil()));
            }
        });

        $ids = $this->bed->outboxIds();
        $now = new DateTimeImmutable();
        $this->bed->updateOutboxRow($ids[0], [OutboxMessageEntity::COLUMN_PROCESSED_AT => [$now->sub(new DateInterval('P30D')), Types::DATETIME_IMMUTABLE]]);
        $this->bed->updateOutboxRow($ids[1], [OutboxMessageEntity::COLUMN_PROCESSED_AT => [$now->sub(new DateInterval('P30D')), Types::DATETIME_IMMUTABLE]]);
        $this->bed->updateOutboxRow($ids[2], [OutboxMessageEntity::COLUMN_FAILED_AT => [$now->sub(new DateInterval('P40D')), Types::DATETIME_IMMUTABLE]]);
        $this->bed->updateOutboxRow($ids[3], [OutboxMessageEntity::COLUMN_PROCESSED_AT => [$now->sub(new DateInterval('PT1H')), Types::DATETIME_IMMUTABLE]]);

        $processedBefore = $now->sub(new DateInterval('P7D'));
        $deadBefore = $now->sub(new DateInterval('P30D'));

        self::assertSame(2, $this->bed->run(fn (): int => $relay->deleteFinishedBefore($processedBefore, $deadBefore, 2)));
        self::assertSame(1, $this->bed->run(fn (): int => $relay->deleteFinishedBefore($processedBefore, $deadBefore, 2)));
        self::assertSame(0, $this->bed->run(fn (): int => $relay->deleteFinishedBefore($processedBefore, $deadBefore, 2)));

        self::assertSame([$ids[3], $ids[4]], $this->bed->outboxIds());
    }

    public function testEmptyBatchDoesNotWrite(): void
    {
        $outbox = $this->bed->get(OutboxWriterInterface::class);

        $this->bed->run(fn () => $outbox->addMessages([]));

        self::assertSame(0, $this->bed->outboxRowsCount());
    }

    public function testInvalidPayloadRejectsWholeBatchBeforeWrite(): void
    {
        $outbox = $this->bed->get(OutboxWriterInterface::class);

        $this->bed->run(function () use ($outbox): void {
            try {
                $outbox->addMessages([
                    new OutboxMessageModel(OutboxTypeEnum::FileDetached, new FileDetachedEvent(fileId: 'file-1')),
                    new OutboxMessageModel(OutboxTypeEnum::UserUpdated, new FileDetachedEvent(fileId: 'file-2')),
                ]);
                self::fail('Expected LogicException for mismatched outbox type and payload.');
            } catch (LogicException) {
                self::assertSame(0, $this->bed->outboxRowsCount());
            }
        });
    }

    public function testWriterPersistsContractTypeAndPayload(): void
    {
        $writer = $this->bed->get(OutboxWriterInterface::class);
        $fileIds = [UidUtils::generateString(), UidUtils::generateString()];

        $this->bed->run(function () use ($writer, $fileIds): void {
            $writer->addMessages(array_map(
                static fn (string $fileId): OutboxMessageModel => new OutboxMessageModel(
                    OutboxTypeEnum::FileDetached,
                    new FileDetachedEvent(fileId: $fileId),
                ),
                $fileIds,
            ));
            $writer->addMessage(
                OutboxTypeEnum::StoragePurge,
                new StoragePurgeEvent(storageKey: 'files/123'),
            );
        });

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $rows = $connection->fetchAllAssociative(strtr(
            'SELECT {type}, {payload} FROM {table} ORDER BY {type}, {payload}',
            [
                '{type}' => OutboxMessageEntity::COLUMN_TYPE,
                '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
                '{table}' => OutboxMessageEntity::TABLE,
            ],
        ));
        self::assertCount(3, $rows);

        $byType = [];
        foreach ($rows as $row) {
            self::assertIsString($row['type']);
            self::assertIsString($row['payload']);
            self::assertStringNotContainsString('App', $row['payload']);
            $byType[$row['type']][] = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        }

        self::assertSame('storage.purge', array_key_last($byType));
        self::assertSame([['storageKey' => 'files/123']], $byType['storage.purge']);
        self::assertArrayHasKey('file.detached', $byType);
        $payloads = $byType['file.detached'];
        $persistedIds = array_map(
            static function (mixed $payload): string {
                self::assertIsArray($payload);
                self::assertIsString($payload['fileId'] ?? null);

                return $payload['fileId'];
            },
            $payloads,
        );
        sort($fileIds);
        sort($persistedIds);
        self::assertSame($fileIds, $persistedIds);
    }

    /**
     * @param array<string, mixed> $replacements
     */
    private function executeSql(string $sql, array $replacements): void
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(strtr($sql, $replacements));
    }
}
