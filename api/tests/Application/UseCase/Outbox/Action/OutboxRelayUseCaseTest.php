<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Outbox\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\File\FileStatusEnum;
use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Application\Service\User\Lifecycle\UserLifecycleService;
use App\Application\UseCase\Asset\Action\AssetCreateUseCase;
use App\Application\UseCase\Asset\Action\AssetDeleteUseCase;
use App\Application\UseCase\File\Action\FileDeleteUnreferencedUseCase;
use App\Application\UseCase\Outbox\Action\OutboxRelayUseCase;
use App\Application\ValueObject\Common\MoneyVo;
use App\Infrastructure\Persistence\Doctrine\Entity\OutboxMessageEntity;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Handler\ThrowingHandler;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Common\CommandLogCaptureTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Level;
use RuntimeException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Throwable;

final class OutboxRelayUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;
    use CommandLogCaptureTrait;

    public function testRelayDeliversIntentRecordedInTransaction(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $lifecycle = $this->bed->get(UserLifecycleService::class);

        $this->bed->run(fn () => $lifecycle->afterUserPersisted($user, created: false));
        self::assertCount(0, $this->findDispatchedMessages(UserUpdatedEvent::class));

        $this->bed->relayOutbox();

        $this->assertDispatched(
            UserUpdatedEvent::class,
            predicate: static fn (UserUpdatedEvent $event): bool => $event->userId === $user->getId(),
        );
    }

    public function testRelayIsNoOpInsideActiveTransaction(): void
    {
        $relay = $this->bed->get(OutboxRelayUseCase::class);
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);

        $delivered = $this->bed->run(function () use ($relay, $outbox): int {
            $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil()));

            return $relay->relay();
        });

        self::assertSame(0, $delivered);
        self::assertCount(0, $this->findDispatchedMessages(UserUpdatedEvent::class));

        $this->bed->relayOutbox();
        $this->assertDispatched(UserUpdatedEvent::class);
    }

    public function testIntentIsDiscardedOnRollback(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);

        $caught = null;

        try {
            $this->bed->run(function () use ($outbox): void {
                $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil()));

                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        self::assertInstanceOf(RuntimeException::class, $caught);
        self::assertSame('boom', $caught->getMessage());

        self::assertSame(0, $this->bed->relayOutbox());
        $this->assertDispatched(UserUpdatedEvent::class, times: 0);
    }

    public function testFailedIntentIsRetriedLater(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);

        $this->bed->run(fn () => $outbox->addStoragePurge('../escape'));

        self::assertSame(0, $this->bed->relayOutbox(), 'Broken storage key must fail delivery.');

        $row = $this->firstOutboxRow();
        self::assertSame(1, (int) $row['attempts']);
        self::assertNull($row['processed_at']);
        self::assertNull($row['claimed_until']);
        self::assertNotNull($row['last_error']);
        self::assertSame(0, $this->bed->relayOutbox(), 'Failed intent is not retried before its backoff.');
    }

    public function testDeliveredMessageCarriesOutboxIdAsIdempotencyKey(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $this->bed->run(fn () => $this->bed->get(UserLifecycleService::class)
            ->afterUserPersisted($user, created: false));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $outboxId = $connection->fetchOne(strtr(
            'SELECT {id} FROM {table} LIMIT 1',
            [
                '{id}' => OutboxMessageEntity::COLUMN_ID,
                '{table}' => OutboxMessageEntity::TABLE,
            ],
        ));
        self::assertIsString($outboxId);

        $this->bed->relayOutbox();

        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $messageIds = [];
        foreach ($transport->get() as $envelope) {
            if (!$envelope->getMessage() instanceof UserUpdatedEvent) {
                continue;
            }
            foreach ($envelope->all(TransportMessageIdStamp::class) as $stamp) {
                $messageIds[] = $stamp->getId();
            }
        }

        self::assertContains($outboxId, $messageIds);
    }

    public function testExpiredLeaseIsReclaimedByNextPass(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil())));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(strtr(
            "UPDATE {table} SET {claimed_until} = now() - interval '1 hour', {attempts} = 1",
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
            ],
        ));

        self::assertSame(1, $this->bed->relayOutbox());
        $this->assertDispatched(UserUpdatedEvent::class);

        $row = $this->firstOutboxRow();
        self::assertSame(2, (int) $row['attempts']);
        self::assertNotNull($row['processed_at']);
        self::assertNull($row['claimed_until']);
    }

    public function testFailedDeliveryLogsWarningAndContinuesBatch(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(function () use ($outbox): void {
            $outbox->addStoragePurge('../escape');
            $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil()));
        });

        $delivered = 0;
        $handler = $this->withCommandLogger(function () use (&$delivered): void {
            $delivered = $this->bed->relayOutbox();
        });

        self::assertSame(1, $delivered, 'Valid intent must still be delivered after a failed one.');
        $this->assertDispatched(UserUpdatedEvent::class);

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Warning, $records[0]->level);
        self::assertSame('Outbox intent delivery failed.', $records[0]->message);
        self::assertSame('storage_purge', $records[0]->context['kind']);
        self::assertSame(1, $records[0]->context['attempt']);
        self::assertSame(10, $records[0]->context['max_attempts']);
        self::assertIsString($records[0]->context['intent_id']);
        self::assertInstanceOf(Throwable::class, $records[0]->context['exception']);

        $failed = $this->bed->get(EntityManagerInterface::class)->getConnection()->fetchAssociative(
            strtr(
                'SELECT {id}, {last_error}, {processed_at} FROM {table} WHERE {last_error} IS NOT NULL',
                [
                    '{id}' => OutboxMessageEntity::COLUMN_ID,
                    '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                    '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                    '{table}' => OutboxMessageEntity::TABLE,
                ],
            ),
        );
        self::assertIsArray($failed);
        self::assertNotNull($failed['last_error']);
        self::assertNull($failed['processed_at']);
    }

    public function testExhaustedDeliveryLogsError(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addStoragePurge('../escape'));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(strtr(
            'UPDATE {table} SET {attempts} = 9',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
            ],
        ));

        $delivered = 0;
        $handler = $this->withCommandLogger(function () use (&$delivered): void {
            $delivered = $this->bed->relayOutbox();
        });

        self::assertSame(0, $delivered);

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Error, $records[0]->level);
        self::assertSame('Outbox intent delivery exhausted.', $records[0]->message);
        self::assertSame('storage_purge', $records[0]->context['kind']);
        self::assertSame(10, $records[0]->context['attempt']);
        self::assertSame(10, $records[0]->context['max_attempts']);
        self::assertIsString($records[0]->context['intent_id']);
        self::assertInstanceOf(Throwable::class, $records[0]->context['exception']);

        $row = $this->firstOutboxRow();
        self::assertSame(10, (int) $row['attempts']);
        self::assertNotNull($row['last_error']);
        self::assertSame(0, $this->bed->relayOutbox(), 'Exhausted intent must not be claimed again.');
    }

    public function testLoggingFailureDoesNotBreakFailedDeliveryOutcome(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addStoragePurge('../escape'));

        $delivered = 0;
        $this->withCommandHandler(new ThrowingHandler(), function () use (&$delivered): void {
            $delivered = $this->bed->relayOutbox();
        });

        self::assertSame(0, $delivered);

        $row = $this->firstOutboxRow();
        self::assertSame(1, (int) $row['attempts']);
        self::assertNotNull($row['last_error']);
        self::assertNull($row['claimed_until'], 'Failed intent must still be released for retry.');
    }

    public function testExhaustedIntentIsNotClaimed(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil())));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(strtr(
            'UPDATE {table} SET {attempts} = 10',
            [
                '{table}' => OutboxMessageEntity::TABLE,
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
            ],
        ));

        self::assertSame(0, $this->bed->relayOutbox());
        $this->assertDispatched(UserUpdatedEvent::class, times: 0);

        $row = $this->firstOutboxRow();
        self::assertNull($row['processed_at']);
        self::assertNull($row['claimed_until']);
    }

    public function testPromoteKeepsImmutableStorageKeyWithoutOutboxIntent(): void
    {
        $user = $this->bed->seedDefaultUser();
        $file = $this->bed->uploadTmpImage($user->getId());
        $storage = $this->bed->get(FileStorageInterface::class);
        $storageKey = FileModel::storageKey($file->id);

        $this->bed->get(AssetCreateUseCase::class)->execute(
            new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$file->id],
            ),
            userId: $user->getId(),
        );

        self::assertTrue($storage->exists($storageKey));
        self::assertSame(0, $this->outboxRowsCount());

        $this->bed->clear();
        $promoted = $this->bed->findFileById($file->id);
        self::assertNotNull($promoted);
        self::assertSame(FileStatusEnum::Permanent, $promoted->status);
        self::assertSame($storageKey, $promoted->storageKey);
    }

    public function testStoragePurgeIsDeliveredByRelay(): void
    {
        $user = $this->bed->seedDefaultUser();
        $file = $this->bed->uploadTmpImage($user->getId());
        $asset = $this->bed->createAsset(
            ownerId: $user->getId(),
            imageFileIds: [$file->id],
        );
        $storage = $this->bed->get(FileStorageInterface::class);
        $storageKey = FileModel::storageKey($file->id);

        $this->bed->get(AssetDeleteUseCase::class)->execute(
            userId: $user->getId(),
            assetId: $asset->id,
        );
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);

        self::assertTrue($storage->exists($storageKey), 'Purge waits for the relay worker.');
        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($storageKey));
    }

    private function outboxRowsCount(): int
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $count = $connection->fetchOne(strtr(
            'SELECT COUNT(*) FROM {table}',
            ['{table}' => OutboxMessageEntity::TABLE],
        ));

        if (!is_int($count) && !is_string($count)) {
            self::fail('COUNT(*) must be an int or a string.');
        }

        return (int) $count;
    }

    /**
     * @return array{attempts: int|string, last_error: string|null, processed_at: mixed, claimed_until: mixed}
     */
    private function firstOutboxRow(): array
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $row = $connection->fetchAssociative(strtr(
            'SELECT {attempts}, {last_error}, {processed_at}, {claimed_until} FROM {table} LIMIT 1',
            [
                '{attempts}' => OutboxMessageEntity::COLUMN_ATTEMPTS,
                '{last_error}' => OutboxMessageEntity::COLUMN_LAST_ERROR,
                '{processed_at}' => OutboxMessageEntity::COLUMN_PROCESSED_AT,
                '{claimed_until}' => OutboxMessageEntity::COLUMN_CLAIMED_UNTIL,
                '{table}' => OutboxMessageEntity::TABLE,
            ],
        ));
        self::assertIsArray($row);

        $attempts = $row['attempts'] ?? null;
        if (!is_int($attempts) && !is_string($attempts)) {
            self::fail('outbox_messages.attempts must be an int or a string.');
        }

        $lastError = $row['last_error'] ?? null;
        if ($lastError !== null && !is_string($lastError)) {
            self::fail('outbox_messages.last_error must be a string or null.');
        }

        return [
            'attempts' => $attempts,
            'last_error' => $lastError,
            'processed_at' => $row['processed_at'] ?? null,
            'claimed_until' => $row['claimed_until'] ?? null,
        ];
    }
}
