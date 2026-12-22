<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Event\File\FileDetachedEvent;
use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Model\Outbox\OutboxIntentModel;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\OutboxMessageEntity;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Handler\ThrowingHandler;
use App\Tests\Support\Trait\Common\CommandLogCaptureTrait;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Level;
use Symfony\Component\Uid\Uuid;
use Throwable;

final class DoctrineOutboxRepositoryTest extends DatabaseTestCase
{
    use CommandLogCaptureTrait;

    public function testClaimLeasesRowAndIncrementsAttempts(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil())));

        $now = new DateTimeImmutable();
        $leaseUntil = $now->add(new DateInterval('PT60S'));
        $failureAvailableAt = $now->add(new DateInterval('PT60S'));

        $intents = $this->bed->run(fn (): array => $outbox->claimBatch(
            $now,
            $leaseUntil,
            limit: 10,
            maxAttempts: 10,
            failureAvailableAt: $failureAvailableAt,
        ));

        self::assertCount(1, $intents);
        self::assertSame(1, $intents[0]->attempts);
        $row = $this->outboxRow();
        self::assertSame(1, (int) $row['attempts']);
        self::assertSame($leaseUntil->format('Y-m-d H:i:s'), $row['claimed_until']);

        $second = $this->bed->run(fn (): array => $outbox->claimBatch(
            $now,
            $leaseUntil,
            limit: 10,
            maxAttempts: 10,
            failureAvailableAt: $failureAvailableAt,
        ));
        self::assertCount(0, $second, 'Leased row must not be claimed before the lease expires.');

        $later = $leaseUntil->add(new DateInterval('PT1S'));
        $reclaimed = $this->bed->run(fn (): array => $outbox->claimBatch(
            $later,
            $later->add(new DateInterval('PT60S')),
            limit: 10,
            maxAttempts: 10,
            failureAvailableAt: $failureAvailableAt,
        ));
        self::assertCount(1, $reclaimed);
        self::assertSame(2, $reclaimed[0]->attempts);
        self::assertSame(2, (int) $this->outboxRow()['attempts']);
    }

    public function testDecodesLegacyFileReleasedEventAsFileDetachedEvent(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil())));

        $fileId = UidUtils::generateString();
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            strtr(
                'UPDATE {table} SET {payload} = :payload',
                [
                    '{table}' => OutboxMessageEntity::TABLE,
                    '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
                ],
            ),
            [
                'payload' => json_encode(
                    [
                        'class' => 'App\\Application\\Event\\File\\FileReleasedEvent',
                        'data' => ['fileId' => $fileId],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ],
        );

        $now = new DateTimeImmutable();
        /** @var list<OutboxIntentModel> $intents */
        $intents = $this->bed->run(fn (): array => $outbox->claimBatch(
            $now,
            $now->add(new DateInterval('PT60S')),
            limit: 10,
            maxAttempts: 10,
            failureAvailableAt: $now->add(new DateInterval('PT60S')),
        ));

        self::assertCount(1, $intents);
        $message = $intents[0]->message;
        self::assertInstanceOf(FileDetachedEvent::class, $message);
        self::assertSame($fileId, $message->fileId);
    }

    public function testBrokenPayloadIsMarkedFailedAndLoggedAsWarning(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(function () use ($outbox): void {
            $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil()));
            $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil()));
        });

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(strtr(
            "UPDATE {table} SET {payload} = '{broken' WHERE {id} = (SELECT {id} FROM {table} ORDER BY {id} LIMIT 1)",
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
            ],
        ));

        $now = new DateTimeImmutable();
        /** @var list<OutboxIntentModel> $intents */
        $intents = [];
        $handler = $this->withCommandLogger(function () use (&$intents, $outbox, $now): void {
            $intents = $this->bed->run(fn (): array => $outbox->claimBatch(
                $now,
                $now->add(new DateInterval('PT60S')),
                limit: 10,
                maxAttempts: 10,
                failureAvailableAt: $now->add(new DateInterval('PT60S')),
            ));
        });

        self::assertCount(1, $intents, 'Valid intent must still be returned for delivery.');

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Warning, $records[0]->level);
        self::assertSame('Outbox payload decode failed.', $records[0]->message);
        self::assertSame(1, $records[0]->context['attempt']);
        self::assertSame(10, $records[0]->context['max_attempts']);
        self::assertSame('dispatch_message', $records[0]->context['kind']);
        self::assertIsString($records[0]->context['intent_id']);
        self::assertTrue(Uuid::isValid($records[0]->context['intent_id']));
        self::assertInstanceOf(Throwable::class, $records[0]->context['exception']);

        $failed = $connection->fetchAssociative(strtr(
            'SELECT {attempts}, {last_error}, {claimed_until} FROM {table} WHERE {last_error} IS NOT NULL',
            [
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
                '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{table}' => OutboxMessageEntity::TABLE,
            ],
        ));
        self::assertIsArray($failed);
        $attempts = $failed['attempts'] ?? null;
        if (!is_int($attempts) && !is_string($attempts)) {
            self::fail('outbox_messages.attempts must be an int or a string.');
        }
        self::assertSame(1, (int) $attempts);
        self::assertNull($failed['claimed_until']);
    }

    public function testBrokenPayloadOnLastAttemptIsLoggedAsError(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil())));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(strtr(
            "UPDATE {table} SET {payload} = '{broken'",
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
            ],
        ));

        $now = new DateTimeImmutable();
        /** @var list<OutboxIntentModel> $intents */
        $intents = [];
        $handler = $this->withCommandLogger(function () use (&$intents, $outbox, $now): void {
            $intents = $this->bed->run(fn (): array => $outbox->claimBatch(
                $now,
                $now->add(new DateInterval('PT60S')),
                limit: 10,
                maxAttempts: 1,
                failureAvailableAt: $now->add(new DateInterval('PT60S')),
            ));
        });

        self::assertCount(0, $intents);

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Error, $records[0]->level);
        self::assertSame('Outbox payload decode exhausted.', $records[0]->message);
        self::assertSame(1, $records[0]->context['attempt']);
        self::assertSame(1, $records[0]->context['max_attempts']);
        self::assertSame('dispatch_message', $records[0]->context['kind']);
        self::assertInstanceOf(Throwable::class, $records[0]->context['exception']);

        self::assertNotNull($this->outboxRow()['last_error']);
    }

    public function testLoggingFailureDoesNotBreakBrokenPayloadClaim(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(function () use ($outbox): void {
            $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil()));
            $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil()));
        });

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(strtr(
            "UPDATE {table} SET {payload} = '{broken' WHERE {id} = (SELECT {id} FROM {table} ORDER BY {id} LIMIT 1)",
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{payload}' => OutboxMessageEntity::COLUMN_PAYLOAD,
                '{id}' => OutboxMessageEntity::COLUMN_ID,
            ],
        ));

        $now = new DateTimeImmutable();
        /** @var list<OutboxIntentModel> $intents */
        $intents = [];
        $this->withCommandHandler(new ThrowingHandler(), function () use (&$intents, $outbox, $now): void {
            $intents = $this->bed->run(fn (): array => $outbox->claimBatch(
                $now,
                $now->add(new DateInterval('PT60S')),
                limit: 10,
                maxAttempts: 10,
                failureAvailableAt: $now->add(new DateInterval('PT60S')),
            ));
        });

        self::assertCount(1, $intents, 'Valid intent must still be returned for delivery.');
        $failed = $connection->fetchAssociative(strtr(
            'SELECT {id} FROM {table} WHERE {last_error} IS NOT NULL',
            [
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                '{table}' => OutboxMessageEntity::TABLE,
            ],
        ));
        self::assertIsArray($failed);
    }

    public function testCorruptedAttemptsValueStillMarksRowFailed(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil())));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(strtr(
            'UPDATE {table} SET {attempts} = -2',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
            ],
        ));

        $now = new DateTimeImmutable();
        /** @var list<OutboxIntentModel> $intents */
        $intents = [];
        $handler = $this->withCommandLogger(function () use (&$intents, $outbox, $now): void {
            $intents = $this->bed->run(fn (): array => $outbox->claimBatch(
                $now,
                $now->add(new DateInterval('PT60S')),
                limit: 10,
                maxAttempts: 10,
                failureAvailableAt: $now->add(new DateInterval('PT60S')),
            ));
        });

        self::assertCount(0, $intents);
        self::assertNotNull($this->outboxRow()['last_error']);

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Warning, $records[0]->level);
        self::assertSame(0, $records[0]->context['attempt']);
    }

    public function testOutcomeIsIgnoredWhenLeaseIsLost(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil())));

        $now = new DateTimeImmutable();
        $leaseUntil = $now->add(new DateInterval('PT60S'));
        $staleLease = $leaseUntil->add(new DateInterval('PT60S'));

        $intents = $this->bed->run(fn (): array => $outbox->claimBatch(
            $now,
            $leaseUntil,
            limit: 10,
            maxAttempts: 10,
            failureAvailableAt: $now,
        ));
        $id = $intents[0]->id;

        $this->bed->run(fn () => $outbox->markProcessed($id, $staleLease));
        self::assertNull($this->outboxRow()['processed_at']);

        $this->bed->run(fn () => $outbox->markFailed($id, 'error', $now, $staleLease));
        $row = $this->outboxRow();
        self::assertNull($row['last_error']);
        self::assertSame($leaseUntil->format('Y-m-d H:i:s'), $row['claimed_until']);

        $this->bed->run(fn () => $outbox->markProcessed($id, $leaseUntil));
        $row = $this->outboxRow();
        self::assertNotNull($row['processed_at']);
        self::assertNull($row['claimed_until']);
    }

    public function testDeleteProcessedBeforeRespectsLimit(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(function () use ($outbox): void {
            for ($i = 0; $i < 3; ++$i) {
                $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil()));
            }
        });

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(strtr(
            "UPDATE {table} SET {processed_at} = now() - interval '30 days'",
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
            ],
        ));

        $before = new DateTimeImmutable('-7 days');
        $deletedFirst = $this->bed->run(fn (): int => $outbox->deleteProcessedBefore($before, 2));
        self::assertSame(2, $deletedFirst);

        $deletedSecond = $this->bed->run(fn (): int => $outbox->deleteProcessedBefore($before, 2));
        self::assertSame(1, $deletedSecond);

        $deletedThird = $this->bed->run(fn (): int => $outbox->deleteProcessedBefore($before, 2));
        self::assertSame(0, $deletedThird);
    }

    public function testAddMessagesPersistsAllMessages(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $fileIds = [UidUtils::generateString(), UidUtils::generateString(), UidUtils::generateString()];

        $this->bed->run(fn () => $outbox->addMessages(array_map(
            static fn (string $fileId): FileDetachedEvent => new FileDetachedEvent(fileId: $fileId),
            $fileIds,
        )));

        $now = new DateTimeImmutable();
        /** @var list<OutboxIntentModel> $intents */
        $intents = $this->bed->run(fn (): array => $outbox->claimBatch(
            $now,
            $now->add(new DateInterval('PT60S')),
            limit: 10,
            maxAttempts: 10,
            failureAvailableAt: $now->add(new DateInterval('PT60S')),
        ));

        self::assertCount(3, $intents);
        $deliveredFileIds = array_map(
            static fn (OutboxIntentModel $intent): string => $intent->message instanceof FileDetachedEvent
                ? $intent->message->fileId
                : self::fail('Expected FileDetachedEvent.'),
            $intents,
        );
        sort($deliveredFileIds);

        $expectedFileIds = $fileIds;
        sort($expectedFileIds);
        self::assertSame($expectedFileIds, $deliveredFileIds);
    }

    /**
     * @return array{attempts: int|string, processed_at: mixed, claimed_until: mixed, last_error: mixed}
     */
    private function outboxRow(): array
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $row = $connection->fetchAssociative(strtr(
            'SELECT {attempts}, {processed_at}, {claimed_until}, {last_error} FROM {table} LIMIT 1',
            [
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                '{table}' => OutboxMessageEntity::TABLE,
            ],
        ));
        self::assertIsArray($row);

        $attempts = $row['attempts'] ?? null;
        if (!is_int($attempts) && !is_string($attempts)) {
            self::fail('outbox_messages.attempts must be an int or a string.');
        }

        return [
            'attempts' => $attempts,
            'processed_at' => $row['processed_at'] ?? null,
            'claimed_until' => $row['claimed_until'] ?? null,
            'last_error' => $row['last_error'] ?? null,
        ];
    }
}
