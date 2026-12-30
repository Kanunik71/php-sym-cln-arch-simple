<?php

declare(strict_types=1);

namespace App\Application\UseCase\Outbox\Action;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Model\Outbox\OutboxClaimModel;
use App\Application\Model\Outbox\OutboxIntentModel;
use App\Application\Port\Outbox\OutboxDispatcherInterface;
use App\Application\Port\Outbox\OutboxRelayRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Shared\Utils\DateUtils;
use App\Shared\Utils\JitterUtils;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Relay worker of the transactional outbox.
 *
 * Producer use cases only write intents inside their transaction; this service
 * is called by the `app:outbox:relay` job (scheduled every second). Each pass
 * marks unsupported-type and leftover exhausted intents dead, cleans finished
 * rows, claims a batch
 * with a short lease transaction (`FOR UPDATE SKIP LOCKED` + `claim_token`),
 * delivers outside any DB transaction through the dispatcher port, and reports
 * the outcome in another short transaction. Delivery is at-least-once; the
 * intent id is the message idempotency key and adapters are idempotent.
 *
 * The relay knows nothing about concrete effects: routing by `type` lives behind
 * OutboxDispatcherInterface. Failed attempts are retried with exponential
 * backoff and jitter; after maxAttempts the intent becomes terminally failed
 * (`failed_at`) and is deleted later by retention.
 */
final readonly class OutboxRelayUseCase
{
    private const RETRY_JITTER_PERCENT = 10;

    public function __construct(
        private OutboxRelayRepositoryInterface $outboxRepository,
        private OutboxDispatcherInterface $outboxDispatcher,
        private TransactionManagerInterface $transactionManager,
        private LoggerInterface $logger,
        private int $batchSize = 100,
        private int $maxAttempts = 10,
        private int $retryBaseDelaySeconds = 60,
        private int $retryMultiplier = 2,
        private int $retryMaxDelaySeconds = 3600,
        private int $retentionHours = 168,
        private int $deadRetentionHours = 720,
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

        $this->markDeadRows();
        $this->cleanupFinished();

        $delivered = 0;

        while (true) {
            $now = new DateTimeImmutable();
            $leaseUntil = DateUtils::addSeconds($now, $this->leaseSeconds);

            /** @var OutboxClaimModel $claim */
            $claim = $this->transactionManager->run(
                fn (): OutboxClaimModel => $this->outboxRepository->claimBatch(
                    $now,
                    $leaseUntil,
                    $this->batchSize,
                    $this->maxAttempts,
                ),
            );

            if ($claim->intents === []) {
                return $delivered;
            }

            $processedIds = [];
            /** @var array<string, array{intent: OutboxIntentModel, error: string, exception: Throwable}> $failures */
            $failures = [];

            foreach ($claim->intents as $intent) {
                try {
                    $this->outboxDispatcher->deliver($intent);
                    $processedIds[] = $intent->id;
                } catch (Throwable $exception) {
                    $failures[$intent->id] = [
                        'intent' => $intent,
                        'error' => $exception->getMessage(),
                        'exception' => $exception,
                    ];
                }
            }

            $this->reportOutcome($claim->claimToken, $processedIds, $failures);
            $this->logFailures($failures);
            $delivered += count($processedIds);

            JitterUtils::pause($this->batchJitterMs);
        }
    }

    /**
     * @param list<string>                                                                         $processedIds
     * @param array<string, array{intent: OutboxIntentModel, error: string, exception: Throwable}> $failures
     */
    private function reportOutcome(string $claimToken, array $processedIds, array $failures): void
    {
        if ($processedIds === [] && $failures === []) {
            return;
        }

        $failedAt = new DateTimeImmutable();
        /** @var array<string, array{error: string, availableAt: DateTimeImmutable|null}> $failedActions */
        $failedActions = [];

        foreach ($failures as $id => $failure) {
            $intent = $failure['intent'];
            $exhausted = $intent->attempts >= $this->maxAttempts;
            $failedActions[$id] = [
                'error' => $failure['error'],
                'availableAt' => $exhausted
                    ? null
                    : DateUtils::addSeconds($failedAt, $this->retryDelaySeconds($intent->attempts)),
            ];
        }

        $this->transactionManager->run(function () use ($claimToken, $processedIds, $failedActions): void {
            foreach ($processedIds as $id) {
                $this->outboxRepository->markProcessed($id, $claimToken);
            }

            foreach ($failedActions as $id => $action) {
                if ($action['availableAt'] === null) {
                    $this->outboxRepository->markDead($id, $action['error'], $claimToken);
                } else {
                    $this->outboxRepository->markFailed($id, $action['error'], $action['availableAt'], $claimToken);
                }
            }
        });
    }

    private function markDeadRows(): void
    {
        $now = new DateTimeImmutable();

        $this->transactionManager->run(function () use ($now): void {
            $this->outboxRepository->markUnsupportedDead($now, OutboxTypeEnum::cases());
            $this->outboxRepository->markExhaustedDead($now, $this->maxAttempts);
        });
    }

    private function cleanupFinished(): void
    {
        $now = new DateTimeImmutable();
        $processedBefore = DateUtils::subHours($now, $this->retentionHours);
        $deadBefore = DateUtils::subHours($now, $this->deadRetentionHours);

        while (true) {
            /** @var int $deleted */
            $deleted = $this->transactionManager->run(
                fn (): int => $this->outboxRepository->deleteFinishedBefore(
                    $processedBefore,
                    $deadBefore,
                    $this->cleanupBatchSize,
                ),
            );

            if ($deleted < $this->cleanupBatchSize) {
                return;
            }

            JitterUtils::pause($this->batchJitterMs);
        }
    }

    /**
     * @param array<string, array{intent: OutboxIntentModel, error: string, exception: Throwable}> $failures
     */
    private function logFailures(array $failures): void
    {
        foreach ($failures as $failure) {
            $context = $this->failureContext($failure['intent'], $failure['exception']);

            if ($failure['intent']->attempts >= $this->maxAttempts) {
                $this->logger->error('Outbox intent delivery exhausted.', $context);

                continue;
            }

            $this->logger->warning('Outbox intent delivery failed.', $context);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function failureContext(OutboxIntentModel $intent, Throwable $exception): array
    {
        return [
            'intent_id' => $intent->id,
            'type' => $intent->type->value,
            'attempt' => $intent->attempts,
            'max_attempts' => $this->maxAttempts,
            'exception' => $exception,
        ];
    }

    private function retryDelaySeconds(int $attempts): int
    {
        $baseDelay = min(
            $this->retryMaxDelaySeconds,
            (int) ($this->retryBaseDelaySeconds * ($this->retryMultiplier ** max(0, $attempts - 1))),
        );
        $jittered = JitterUtils::addJitter($baseDelay, self::RETRY_JITTER_PERCENT);

        return min($this->retryMaxDelaySeconds, $jittered);
    }
}
