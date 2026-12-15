<?php

declare(strict_types=1);

namespace App\Application\Service\Outbox;

use App\Application\Enum\Outbox\OutboxKindEnum;
use App\Application\Model\Outbox\OutboxIntentModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\Messaging\MessageBusInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use DateInterval;
use DateTimeImmutable;
use LogicException;
use Throwable;

/**
 * Relay worker of the transactional outbox.
 *
 * Producer use cases only write intents inside their transaction; this service
 * is called by the `app:outbox:relay` job (scheduled every second) and delivers
 * pending intents in batches. A nested call inside an active transaction is a
 * no-op guard: delivery belongs to the worker, never to the request commit.
 *
 * Delivery is at-least-once; adapters are idempotent (`delete` skips a missing
 * key, recalculation is repeatable). A failed delivery is marked in the outbox
 * and retried with a delay, it never rolls back the committed aggregate change.
 */
final readonly class OutboxRelayService
{
    public function __construct(
        private OutboxRepositoryInterface $outboxRepository,
        private MessageBusInterface $messageBus,
        private FileStorageInterface $fileStorage,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 100,
        private int $maxAttempts = 10,
        private int $retryDelaySeconds = 60,
        private int $retentionHours = 168,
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

        $delivered = 0;
        $cleanupPending = true;

        while (true) {
            /** @var int $claimedInBatch */
            $claimedInBatch = 0;
            /** @var int $deliveredInBatch */
            $deliveredInBatch = 0;

            $this->transactionManager->run(
                function () use (&$claimedInBatch, &$deliveredInBatch, &$cleanupPending): void {
                    $now = new DateTimeImmutable();

                    if ($cleanupPending) {
                        $this->outboxRepository->deleteProcessedBefore(
                            $now->sub(new DateInterval(sprintf('PT%dH', $this->retentionHours))),
                        );
                        $cleanupPending = false;
                    }

                    $failureAvailableAt = $now->add(
                        new DateInterval(sprintf('PT%dS', $this->retryDelaySeconds)),
                    );

                    $intents = $this->outboxRepository->claimBatch(
                        $now,
                        $this->batchSize,
                        $this->maxAttempts,
                        $failureAvailableAt,
                    );
                    $claimedInBatch = count($intents);

                    foreach ($intents as $intent) {
                        try {
                            $this->deliver($intent);
                            $this->outboxRepository->markProcessed($intent->id);
                            ++$deliveredInBatch;
                        } catch (Throwable $exception) {
                            $this->outboxRepository->markFailed(
                                $intent->id,
                                $exception->getMessage(),
                                $failureAvailableAt,
                            );
                        }
                    }
                },
            );

            $delivered += $deliveredInBatch;

            if ($claimedInBatch === 0) {
                return $delivered;
            }
        }
    }

    private function deliver(OutboxIntentModel $intent): void
    {
        match ($intent->kind) {
            OutboxKindEnum::DispatchMessage => $this->messageBus->dispatch(
                $intent->message ?? throw new LogicException(sprintf('Outbox intent "%s" has no message.', $intent->id)),
            ),
            OutboxKindEnum::StoragePurge => $this->fileStorage->delete(
                $intent->storageKey ?? throw new LogicException(sprintf('Outbox intent "%s" has no storage key.', $intent->id)),
            ),
        };
    }
}
