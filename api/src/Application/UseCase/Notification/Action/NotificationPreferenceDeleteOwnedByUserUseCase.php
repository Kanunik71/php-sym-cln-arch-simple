<?php

declare(strict_types=1);

namespace App\Application\UseCase\Notification\Action;

use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Notification\Lifecycle\NotificationPreferenceLifecycleService;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\JitterUtils;

final readonly class NotificationPreferenceDeleteOwnedByUserUseCase
{
    public function __construct(
        private NotificationPreferenceRepositoryInterface $preferenceRepository,
        private NotificationPreferenceLifecycleService $preferenceLifecycleService,
        private TransactionManagerInterface $transactionManager,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(string $userId): void
    {
        BatchUtils::stream(
            fetch: fn (string $cursor): array => $this->preferenceRepository->listByOwnerIdBatch(
                $userId,
                $cursor,
                $this->batchSize,
            ),
            cursorOf: static fn (array $batch): string => BatchUtils::last($batch)->id,
            handle: function (array $batch): void {
                $this->transactionManager->run(function () use ($batch): void {
                    foreach ($batch as $preference) {
                        $this->preferenceLifecycleService->delete($preference);
                    }
                });
                JitterUtils::pause($this->batchJitterMs);
            },
        );
    }
}
