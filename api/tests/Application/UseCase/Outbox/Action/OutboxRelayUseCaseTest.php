<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Outbox\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\File\FileStatusEnum;
use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\StoragePurgeEvent;
use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\Outbox\OutboxDispatcherInterface;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use App\Application\Service\User\Lifecycle\UserLifecycleService;
use App\Application\UseCase\Asset\Action\AssetCreateUseCase;
use App\Application\UseCase\Asset\Action\AssetDeleteUseCase;
use App\Application\UseCase\File\Action\FileDeleteUnreferencedUseCase;
use App\Application\UseCase\Outbox\Action\OutboxRelayUseCase;
use App\Application\UseCase\Retention\Action\DeletedCleanupUseCase;
use App\Application\ValueObject\Common\MoneyVo;
use App\Infrastructure\Persistence\Doctrine\Entity\OutboxMessageEntity;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Handler\ThrowingHandler;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Common\CommandLogCaptureTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionMethod;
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

        $this->bed->run(fn () => $lifecycle->afterUserPersisted($user, created: false, accountId: UidUtils::nil()));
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
        $outbox = $this->writer();

        $delivered = $this->bed->run(function () use ($relay, $outbox): int {
            $outbox->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil()));

            return $relay->relay();
        });

        self::assertSame(0, $delivered);
        self::assertCount(0, $this->findDispatchedMessages(UserUpdatedEvent::class));

        $this->bed->relayOutbox();
        $this->assertDispatched(UserUpdatedEvent::class);
    }

    public function testIntentIsDiscardedOnRollback(): void
    {
        $outbox = $this->writer();

        $caught = null;

        try {
            $this->bed->run(function () use ($outbox): void {
                $outbox->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil()));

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
        $outbox = $this->writer();

        $this->bed->run(fn () => $outbox->addMessage(OutboxTypeEnum::StoragePurge, new StoragePurgeEvent(storageKey: '../escape')));

        self::assertSame(0, $this->bed->relayOutbox(), 'Broken storage key must fail delivery.');

        $row = $this->firstOutboxRow();
        self::assertSame(1, $row['attempts']);
        self::assertNull($row['processed_at']);
        self::assertNull($row['failed_at']);
        self::assertNull($row['claimed_until']);
        self::assertNull($row['claim_token']);
        self::assertNotNull($row['last_error']);
        self::assertNotNull($row['available_at']);
        self::assertSame(0, $this->bed->relayOutbox(), 'Failed intent is not retried before its backoff.');
    }

    public function testDeliveredMessageCarriesOutboxIdAsIdempotencyKey(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $this->bed->run(fn () => $this->bed->get(UserLifecycleService::class)
            ->afterUserPersisted($user, created: false, accountId: UidUtils::nil()));

        $connection = $this->connection();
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
        $outbox = $this->writer();
        $this->bed->run(fn () => $outbox->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil())));
        $id = $this->bed->outboxIds()[0];

        $this->bed->updateOutboxRow($id, [
            OutboxMessageEntity::COLUMN_CLAIMED_UNTIL => [new DateTimeImmutable('-1 hour'), Types::DATETIME_IMMUTABLE],
            OutboxMessageEntity::COLUMN_ATTEMPTS => [1, ParameterType::INTEGER],
        ]);

        self::assertSame(1, $this->bed->relayOutbox());
        $this->assertDispatched(UserUpdatedEvent::class);

        $row = $this->bed->outboxRow($id);
        self::assertSame(2, $row['attempts']);
        self::assertNotNull($row['processed_at']);
        self::assertNull($row['claimed_until']);
        self::assertNull($row['claim_token']);
    }

    public function testFailedDeliveryLogsWarningAndContinuesBatch(): void
    {
        $outbox = $this->writer();
        $this->bed->run(function () use ($outbox): void {
            $outbox->addMessage(OutboxTypeEnum::StoragePurge, new StoragePurgeEvent(storageKey: '../escape'));
            $outbox->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil()));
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
        self::assertSame('storage.purge', $records[0]->context['type']);
        self::assertSame(1, $records[0]->context['attempt']);
        self::assertSame(10, $records[0]->context['max_attempts']);
        self::assertIsString($records[0]->context['intent_id']);
        self::assertInstanceOf(Throwable::class, $records[0]->context['exception']);

        $failed = $this->firstOutboxRow();
        self::assertNotNull($failed['last_error']);
        self::assertNull($failed['processed_at']);
        self::assertNull($failed['failed_at']);
        self::assertNull($failed['claim_token']);
    }

    public function testExhaustedDeliveryLogsError(): void
    {
        $outbox = $this->writer();
        $this->bed->run(fn () => $outbox->addMessage(OutboxTypeEnum::StoragePurge, new StoragePurgeEvent(storageKey: '../escape')));

        $id = $this->bed->outboxIds()[0];
        $this->bed->updateOutboxRow($id, [OutboxMessageEntity::COLUMN_ATTEMPTS => [9, ParameterType::INTEGER]]);

        $delivered = 0;
        $handler = $this->withCommandLogger(function () use (&$delivered): void {
            $delivered = $this->bed->relayOutbox();
        });

        self::assertSame(0, $delivered);

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Error, $records[0]->level);
        self::assertSame('Outbox intent delivery exhausted.', $records[0]->message);
        self::assertSame('storage.purge', $records[0]->context['type']);
        self::assertSame(10, $records[0]->context['attempt']);
        self::assertSame(10, $records[0]->context['max_attempts']);
        self::assertIsString($records[0]->context['intent_id']);
        self::assertInstanceOf(Throwable::class, $records[0]->context['exception']);

        $row = $this->bed->outboxRow($id);
        self::assertSame(10, $row['attempts']);
        self::assertNotNull($row['last_error']);
        self::assertNotNull($row['failed_at']);
        self::assertNull($row['processed_at']);
        self::assertNull($row['claim_token']);
        self::assertSame(0, $this->bed->relayOutbox(), 'Exhausted intent must not be claimed again.');
    }

    public function testLoggingFailureDoesNotBreakFailedDeliveryOutcome(): void
    {
        $outbox = $this->writer();
        $this->bed->run(fn () => $outbox->addMessage(OutboxTypeEnum::StoragePurge, new StoragePurgeEvent(storageKey: '../escape')));

        $delivered = 0;
        $this->withCommandHandler(new ThrowingHandler(), function () use (&$delivered): void {
            $delivered = $this->bed->relayOutbox();
        });

        self::assertSame(0, $delivered);

        $row = $this->firstOutboxRow();
        self::assertSame(1, $row['attempts']);
        self::assertNotNull($row['last_error']);
        self::assertNull($row['failed_at']);
        self::assertNull($row['claimed_until'], 'Failed intent must still be released for retry.');
    }

    public function testExhaustedIntentBecomesDeadAndIsNotClaimed(): void
    {
        $outbox = $this->writer();
        $this->bed->run(fn () => $outbox->addMessage(OutboxTypeEnum::StoragePurge, new StoragePurgeEvent(storageKey: '../escape')));
        $id = $this->bed->outboxIds()[0];
        $this->bed->updateOutboxRow($id, [OutboxMessageEntity::COLUMN_ATTEMPTS => [9, ParameterType::INTEGER]]);

        self::assertSame(0, $this->bed->relayOutbox());

        $row = $this->bed->outboxRow($id);
        self::assertSame(10, $row['attempts']);
        self::assertNotNull($row['failed_at']);
        self::assertNotNull($row['last_error']);
        self::assertNull($row['processed_at']);
        self::assertSame(0, $this->bed->relayOutbox());
    }

    public function testExhaustedPendingRowsAreMarkedDeadOnRelayStart(): void
    {
        $outbox = $this->writer();
        $this->bed->run(function () use ($outbox): void {
            $outbox->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil()));
            $outbox->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil()));
        });
        [$stale, $leased] = $this->bed->outboxIds();
        $foreignToken = UidUtils::generateString();
        $this->bed->updateOutboxRow($stale, [OutboxMessageEntity::COLUMN_ATTEMPTS => [10, ParameterType::INTEGER]]);
        $this->bed->updateOutboxRow($leased, [
            OutboxMessageEntity::COLUMN_ATTEMPTS => [10, ParameterType::INTEGER],
            OutboxMessageEntity::COLUMN_CLAIMED_UNTIL => [new DateTimeImmutable('+1 hour'), Types::DATETIME_IMMUTABLE],
            OutboxMessageEntity::COLUMN_CLAIM_TOKEN => [$foreignToken, 'uuid'],
        ]);

        self::assertSame(0, $this->bed->relayOutbox());
        $this->assertDispatched(UserUpdatedEvent::class, times: 0);

        $staleRow = $this->bed->outboxRow($stale);
        self::assertNotNull($staleRow['failed_at']);
        self::assertSame('Outbox attempts exhausted.', $staleRow['last_error']);
        self::assertNull($staleRow['claim_token']);

        $leasedRow = $this->bed->outboxRow($leased);
        self::assertNull($leasedRow['failed_at']);
        self::assertSame($foreignToken, $leasedRow['claim_token']);
        self::assertNotNull($leasedRow['claimed_until']);
    }

    public function testRetryUsesExponentialBackoffWithCap(): void
    {
        $outbox = $this->writer();
        $this->bed->run(fn () => $outbox->addMessage(OutboxTypeEnum::StoragePurge, new StoragePurgeEvent(storageKey: '../escape')));
        $id = $this->bed->outboxIds()[0];

        self::assertSame(0, $this->bed->relayOutbox());
        $first = $this->retryDelaySecondsInDb($id);
        self::assertGreaterThanOrEqual(58.0, $first);
        self::assertLessThanOrEqual(66.5, $first);

        $this->bed->updateOutboxRow($id, [
            OutboxMessageEntity::COLUMN_ATTEMPTS => [3, ParameterType::INTEGER],
            OutboxMessageEntity::COLUMN_AVAILABLE_AT => [new DateTimeImmutable('-1 minute'), Types::DATETIME_IMMUTABLE],
        ]);
        self::assertSame(0, $this->bed->relayOutbox());
        $second = $this->retryDelaySecondsInDb($id);
        self::assertGreaterThanOrEqual(475.0, $second);
        self::assertLessThanOrEqual(530.0, $second);

        $this->bed->updateOutboxRow($id, [
            OutboxMessageEntity::COLUMN_ATTEMPTS => [7, ParameterType::INTEGER],
            OutboxMessageEntity::COLUMN_AVAILABLE_AT => [new DateTimeImmutable('-1 minute'), Types::DATETIME_IMMUTABLE],
        ]);
        self::assertSame(0, $this->bed->relayOutbox());
        $capped = $this->retryDelaySecondsInDb($id);
        self::assertGreaterThanOrEqual(3595.0, $capped);
        self::assertLessThanOrEqual(3602.0, $capped);
    }

    public function testUnsupportedTypeIsMarkedDeadWithoutBlockingValidBatch(): void
    {
        $outbox = $this->writer();
        $this->bed->run(fn () => $outbox->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil())));
        $id = $this->bed->insertRawOutboxIntent('unknown.type', '{}');

        $delivered = $this->bed->relayOutbox();

        self::assertSame(1, $delivered);
        $this->assertDispatched(UserUpdatedEvent::class);

        $row = $this->bed->outboxRow($id);
        self::assertSame(0, $row['attempts'], 'Unsupported row must be quarantined before claim.');
        self::assertNotNull($row['failed_at']);
        self::assertSame('Unsupported outbox intent type.', $row['last_error']);
        self::assertNull($row['processed_at']);
        self::assertNull($row['claim_token']);
    }

    public function testDecodeFailureIsRetriedAsDeliveryFailure(): void
    {
        $outbox = $this->writer();
        $this->bed->run(fn () => $outbox->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil())));
        $id = $this->bed->outboxIds()[0];
        $this->bed->updateOutboxRow($id, [
            OutboxMessageEntity::COLUMN_PAYLOAD => ['{broken', ParameterType::STRING],
        ]);

        $delivered = 0;
        $handler = $this->withCommandLogger(function () use (&$delivered): void {
            $delivered = $this->bed->relayOutbox();
        });
        self::assertSame(0, $delivered);
        self::assertCount(1, $handler->getRecords());
        self::assertSame(Level::Warning, $handler->getRecords()[0]->level);
        self::assertSame('Outbox intent delivery failed.', $handler->getRecords()[0]->message);
        self::assertSame('user.updated', $handler->getRecords()[0]->context['type']);
        self::assertNull($this->bed->outboxRow($id)['failed_at']);
        self::assertNotNull($this->bed->outboxRow($id)['last_error']);

        $this->bed->updateOutboxRow($id, [
            OutboxMessageEntity::COLUMN_ATTEMPTS => [9, ParameterType::INTEGER],
            OutboxMessageEntity::COLUMN_AVAILABLE_AT => [new DateTimeImmutable('-1 minute'), Types::DATETIME_IMMUTABLE],
        ]);
        $handler = $this->withCommandLogger(function () use (&$delivered): void {
            $delivered = $this->bed->relayOutbox();
        });
        self::assertSame(0, $delivered);
        self::assertCount(1, $handler->getRecords());
        self::assertSame(Level::Error, $handler->getRecords()[0]->level);
        self::assertSame('Outbox intent delivery exhausted.', $handler->getRecords()[0]->message);
        self::assertNotNull($this->bed->outboxRow($id)['failed_at']);
    }

    public function testDeadAndProcessedRowsAreCleanedUpByRetentionInBatches(): void
    {
        $outbox = $this->writer();
        $this->bed->run(function () use ($outbox): void {
            for ($i = 0; $i < 7; ++$i) {
                $outbox->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: UidUtils::nil(), accountId: UidUtils::nil()));
            }
        });
        $ids = $this->bed->outboxIds();
        foreach ([0, 1] as $index) {
            $this->bed->updateOutboxRow($ids[$index], [
                OutboxMessageEntity::COLUMN_PROCESSED_AT => [new DateTimeImmutable('-30 days'), Types::DATETIME_IMMUTABLE],
            ]);
        }
        foreach ([2, 3] as $index) {
            $this->bed->updateOutboxRow($ids[$index], [
                OutboxMessageEntity::COLUMN_FAILED_AT => [new DateTimeImmutable('-40 days'), Types::DATETIME_IMMUTABLE],
                OutboxMessageEntity::COLUMN_LAST_ERROR => ['dead', ParameterType::STRING],
            ]);
        }
        $this->bed->updateOutboxRow($ids[4], [
            OutboxMessageEntity::COLUMN_PROCESSED_AT => [new DateTimeImmutable('-1 hour'), Types::DATETIME_IMMUTABLE],
        ]);
        $this->bed->updateOutboxRow($ids[5], [
            OutboxMessageEntity::COLUMN_FAILED_AT => [new DateTimeImmutable('-1 hour'), Types::DATETIME_IMMUTABLE],
            OutboxMessageEntity::COLUMN_LAST_ERROR => ['recent dead', ParameterType::STRING],
        ]);
        $this->bed->updateOutboxRow($ids[6], [
            OutboxMessageEntity::COLUMN_AVAILABLE_AT => [new DateTimeImmutable('+1 hour'), Types::DATETIME_IMMUTABLE],
        ]);

        $relay = $this->buildRelay(
            $this->bed->get(OutboxDispatcherInterface::class),
            cleanupBatchSize: 1,
        );

        self::assertSame(0, $relay->relay());
        self::assertSame([$ids[4], $ids[5], $ids[6]], $this->bed->outboxIds());
    }

    public function testDeliveryLogsAreEmittedOnlyAfterCommittedOutcome(): void
    {
        $outbox = $this->writer();
        $this->bed->run(fn () => $outbox->addMessage(OutboxTypeEnum::StoragePurge, new StoragePurgeEvent(storageKey: '../escape')));

        $probe = new TransactionProbeHandler($this->connection());
        $delivered = 0;
        $this->withCommandHandler($probe, function () use (&$delivered): void {
            $delivered = $this->bed->relayOutbox();
        });

        self::assertSame(0, $delivered);
        self::assertFalse($probe->inTransaction, 'Delivery log must be written outside the repeatable outcome transaction.');
        self::assertSame(1, $probe->records);
        self::assertNotNull($this->firstOutboxRow()['last_error']);
    }

    public function testDeliveryLogIsEmittedOnceWhenOutcomeTransactionRetries(): void
    {
        $outbox = $this->writer();
        $this->bed->run(fn () => $outbox->addMessage(OutboxTypeEnum::StoragePurge, new StoragePurgeEvent(storageKey: '../escape')));

        $probe = new TransactionProbeHandler($this->connection());
        $transactionManager = new RetryingOutcomeTransactionManager(
            $this->bed->get(TransactionManagerInterface::class),
        );
        $relay = new OutboxRelayUseCase(
            $this->bed->outboxRelayRepository(),
            $this->bed->get(OutboxDispatcherInterface::class),
            $transactionManager,
            new Logger('command', [$probe]),
            batchJitterMs: 0,
        );

        self::assertSame(0, $relay->relay());
        self::assertSame(1, $probe->records, 'A retried outcome transaction must not duplicate delivery logs.');
        self::assertFalse($probe->inTransaction);
        $row = $this->firstOutboxRow();
        self::assertNotNull($row['last_error']);
        self::assertNull($row['failed_at']);
    }

    public function testRetryDelayAppliesJitter(): void
    {
        $relay = $this->bed->get(OutboxRelayUseCase::class);
        $method = new ReflectionMethod($relay, 'retryDelaySeconds');
        $delays = [];

        for ($i = 0; $i < 20; ++$i) {
            $delay = $method->invoke($relay, 1);
            self::assertIsInt($delay);
            self::assertGreaterThanOrEqual(60, $delay);
            self::assertLessThanOrEqual(66, $delay);
            $delays[] = $delay;
        }

        self::assertGreaterThan(60, max($delays), 'Jitter must sometimes add delay above the base value.');
    }

    public function testPromoteKeepsImmutableStorageKeyWithoutOutboxIntent(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->createAccountFor($user->getId());
        $file = $this->createScopedFile($accountId, $user->getId());
        $storage = $this->bed->get(FileStorageInterface::class);
        $storageKey = FileModel::storageKey($file->id);
        $storage->write($storageKey, 'x');

        $this->bed->get(AssetCreateUseCase::class)->execute(
            new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$file->id],
            ),
            userId: $user->getId(),
            accountId: $accountId,
        );

        self::assertTrue($storage->exists($storageKey));
        self::assertSame(0, $this->bed->outboxRowsCount());

        $this->bed->clear();
        $promoted = $this->bed->findFileById($file->id);
        self::assertNotNull($promoted);
        self::assertSame(FileStatusEnum::Permanent, $promoted->status);
        self::assertSame($storageKey, $promoted->storageKey);
    }

    public function testStoragePurgeIsDeliveredByRelay(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->createAccountFor($user->getId());
        $file = $this->createScopedFile($accountId, $user->getId());
        $storage = $this->bed->get(FileStorageInterface::class);
        $storageKey = FileModel::storageKey($file->id);
        $storage->write($storageKey, 'x');

        $now = new DateTimeImmutable();
        $asset = $this->bed->run(fn (): AssetModel => $this->bed->assetRepository()->save(new AssetModel(
            id: UidUtils::generateString(),
            accountId: $accountId,
            name: 'Laptop',
            price: new MoneyVo(999.99),
            type: AssetTypeEnum::Physical,
            ownerId: $user->getId(),
            createdAt: $now,
            updatedAt: $now,
        )));
        $this->bed->run(fn () => $this->bed->assetImageLink()->replace($asset->id, [$file->id]));

        $this->bed->get(AssetDeleteUseCase::class)->execute(
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);
        $this->connection()->executeStatement(
            'UPDATE files SET deleted_at = NOW() - INTERVAL \'40 days\' WHERE id = CAST(:id AS uuid)',
            ['id' => $file->id],
        );
        (new DeletedCleanupUseCase(
            $this->bed->retentionRepository(),
            $this->bed->get(StoragePurgeService::class),
            $this->bed->get(TransactionManagerInterface::class),
            retentionDays: 30,
            batchSize: 100,
            batchJitterMs: 0,
        ))->execute();

        self::assertTrue($storage->exists($storageKey), 'Purge waits for the relay worker.');
        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($storageKey));
    }

    private function createAccountFor(string $userId): string
    {
        $accounts = $this->bed->accountRepository();
        $account = $this->bed->run(
            fn (): AccountModel => $accounts->save(AccountModel::create('Account', $userId)),
        );
        $this->bed->run(
            fn (): AccountMemberModel => $accounts->addMember(
                AccountMemberModel::create($account->id, $userId, AccountRoleEnum::Owner),
            ),
        );

        return $account->id;
    }

    private function createScopedFile(string $accountId, string $ownerId): FileModel
    {
        return $this->bed->run(fn (): FileModel => $this->bed->fileRepository()->save(
            FileModel::createTemporary(
                ownerId: $ownerId,
                originalName: 'file.jpg',
                mimeType: 'image/jpeg',
                sizeBytes: 1,
                accountId: $accountId,
            ),
        ));
    }

    private function writer(): OutboxWriterInterface
    {
        return $this->bed->get(OutboxWriterInterface::class);
    }

    private function connection(): Connection
    {
        return $this->bed->get(EntityManagerInterface::class)->getConnection();
    }

    private function buildRelay(
        OutboxDispatcherInterface $dispatcher,
        ?LoggerInterface $logger = null,
        int $cleanupBatchSize = 1000,
    ): OutboxRelayUseCase {
        return new OutboxRelayUseCase(
            $this->bed->outboxRelayRepository(),
            $dispatcher,
            $this->bed->get(TransactionManagerInterface::class),
            $logger ?? new NullLogger(),
            batchJitterMs: 0,
            cleanupBatchSize: $cleanupBatchSize,
        );
    }

    /**
     * @return array{attempts: int, processed_at: mixed, claimed_until: mixed, claim_token: mixed, failed_at: mixed, available_at: mixed, last_error: mixed}
     */
    private function firstOutboxRow(): array
    {
        $ids = $this->bed->outboxIds();
        self::assertNotEmpty($ids);

        return $this->bed->outboxRow($ids[0]);
    }

    private function retryDelaySecondsInDb(string $id): float
    {
        $value = $this->connection()->fetchOne(
            strtr(
                'SELECT EXTRACT(EPOCH FROM ({available_at} - NOW())) FROM {table} WHERE {id} = CAST(:id AS uuid)',
                [
                    '{available_at}' => OutboxMessageEntity::COLUMN_AVAILABLE_AT,
                    '{table}' => OutboxMessageEntity::TABLE,
                    '{id}' => OutboxMessageEntity::COLUMN_ID,
                ],
            ),
            ['id' => $id],
        );

        return is_numeric($value) ? (float) $value : self::fail('available_at delta must be numeric.');
    }
}

/**
 * @internal
 */
final class TransactionProbeHandler extends AbstractProcessingHandler
{
    public ?bool $inTransaction = null;

    public int $records = 0;

    public function __construct(
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function write(LogRecord $record): void
    {
        ++$this->records;
        $this->inTransaction = $this->connection->isTransactionActive();
    }
}

/**
 * @internal
 */
final class RetryingOutcomeTransactionManager implements TransactionManagerInterface
{
    private int $runs = 0;

    public function __construct(
        private readonly TransactionManagerInterface $inner,
    ) {
    }

    public function run(callable $operation): mixed
    {
        ++$this->runs;
        if ($this->runs === 4) {
            $this->inner->run($operation);
        }

        return $this->inner->run($operation);
    }

    public function isActive(): bool
    {
        return $this->inner->isActive();
    }
}
