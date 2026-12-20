<?php

declare(strict_types=1);

namespace App\Application\UseCase\Outbox\Action;

use App\Application\Enum\Outbox\OutboxKindEnum;
use App\Application\Model\Outbox\OutboxIntentModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\Messaging\MessageBusInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Shared\Utils\DateUtils;
use App\Shared\Utils\JitterUtils;
use DateTimeImmutable;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Relay worker of the transactional outbox.
 *
 * Producer use cases only write intents inside their transaction; this service
 * is called by the `app:outbox:relay` job (scheduled every second). Each pass
 * claims a batch with a short lease transaction (`FOR UPDATE SKIP LOCKED`),
 * delivers outside any DB transaction, and reports the outcome in another
 * short transaction. A crashed worker leaves the lease to expire, so pending
 * rows are reclaimed by the next pass (at-least-once, no DB locks on I/O).
 *
 * Delivery is at-least-once; the intent id travel as the message idempotency
 * key (`AMQP message_id`) and adapters are idempotent (`delete` skips a
 * missing key, recalculation is repeatable). A failed delivery is marked in
 * the outbox and retried with a delay; it never rolls back the committed
 * aggregate change. Between batches the worker pauses for a random jitter so
 * parallel workers do not hit the database in lockstep.
 */
final readonly class OutboxRelayUseCase
{
    public function __construct(
        private OutboxRepositoryInterface $outboxRepository,
        private MessageBusInterface $messageBus,
        private FileStorageInterface $fileStorage,
        private TransactionManagerInterface $transactionManager,
        private LoggerInterface $logger,
        private int $batchSize = 100,
        private int $maxAttempts = 10,
        private int $retryDelaySeconds = 60,
        private int $retentionHours = 168,
        private int $leaseSeconds = 300,
        private int $batchJitterMs = 100,
        private int $cleanupBatchSize = 1000,
    ) {
    }

    /**
     * Delivers all currently available intents; returns the delivered count.
     */
    public function relay(): int
    {
        if ($this->transactionManager->isActive()) {
            return 0;
        }

        $this->cleanupProcessed();

        $delivered = 0;

        while (true) {
            $now = new DateTimeImmutable();
            $leaseUntil = DateUtils::addSeconds($now, $this->leaseSeconds);
            $failureAvailableAt = DateUtils::addSeconds($now, $this->retryDelaySeconds);

            /** @var list<OutboxIntentModel> $intents */
            $intents = $this->transactionManager->run(
                fn (): array => $this->outboxRepository->claimBatch(
                    $now,
                    $leaseUntil,
                    $this->batchSize,
                    $this->maxAttempts,
                    $failureAvailableAt,
                ),
            );

            if ($intents === []) {
                return $delivered;
            }

            $processedIds = [];
            /** @var array<string, string> $failures */
            $failures = [];

            foreach ($intents as $intent) {
                try {
                    $this->deliver($intent);
                    $processedIds[] = $intent->id;
                } catch (Throwable $exception) {
                    $failures[$intent->id] = $exception->getMessage();
                    $this->logDeliveryFailure($intent, $exception);
                }
            }

            $this->reportOutcome($leaseUntil, $processedIds, $failures);
            $delivered += count($processedIds);

            JitterUtils::pause($this->batchJitterMs);
        }
    }

    /**
     * @param list<string>          $processedIds
     * @param array<string, string> $failures
     */
    private function reportOutcome(DateTimeImmutable $leaseUntil, array $processedIds, array $failures): void
    {
        if ($processedIds === [] && $failures === []) {
            return;
        }

        $this->transactionManager->run(function () use ($leaseUntil, $processedIds, $failures): void {
            foreach ($processedIds as $id) {
                $this->outboxRepository->markProcessed($id, $leaseUntil);
            }

            $failureAvailableAt = DateUtils::addSeconds(new DateTimeImmutable(), $this->retryDelaySeconds);

            foreach ($failures as $id => $error) {
                $this->outboxRepository->markFailed($id, $error, $failureAvailableAt, $leaseUntil);
            }
        });
    }

    private function cleanupProcessed(): void
    {
        $before = DateUtils::subHours(new DateTimeImmutable(), $this->retentionHours);

        while (true) {
            /** @var int $deleted */
            $deleted = $this->transactionManager->run(
                fn (): int => $this->outboxRepository->deleteProcessedBefore($before, $this->cleanupBatchSize),
            );

            if ($deleted < $this->cleanupBatchSize) {
                return;
            }

            JitterUtils::pause($this->batchJitterMs);
        }
    }

    private function logDeliveryFailure(OutboxIntentModel $intent, Throwable $exception): void
    {
        $context = [
            'intent_id' => $intent->id,
            'kind' => $intent->kind->value,
            'attempt' => $intent->attempts,
            'max_attempts' => $this->maxAttempts,
            'exception' => $exception,
        ];

        if ($intent->attempts >= $this->maxAttempts) {
            $this->logger->error('Outbox intent delivery exhausted.', $context);

            return;
        }

        $this->logger->warning('Outbox intent delivery failed.', $context);
    }

    private function deliver(OutboxIntentModel $intent): void
    {
        match ($intent->kind) {
            OutboxKindEnum::DispatchMessage => $this->messageBus->dispatch(
                $intent->message ?? throw new LogicException(sprintf('Outbox intent "%s" has no message.', $intent->id)),
                $intent->id,
            ),
            OutboxKindEnum::StoragePurge => $this->fileStorage->delete(
                $intent->storageKey ?? throw new LogicException(sprintf('Outbox intent "%s" has no storage key.', $intent->id)),
            ),
        };
    }
}
