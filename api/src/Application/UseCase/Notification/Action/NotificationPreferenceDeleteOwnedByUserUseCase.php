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
        $cursor = BatchUtils::FIRST_CURSOR;

        while (true) {
            /** @var string|null $nextCursor */
            $nextCursor = $this->transactionManager->run(function () use ($userId, $cursor): ?string {
                $preferences = $this->preferenceRepository->listByOwnerIdBatch($userId, $cursor, $this->batchSize);

                if ($preferences === []) {
                    return null;
                }

                $lastId = null;

                foreach ($preferences as $preference) {
                    $lastId = $preference->id;
                    $this->preferenceLifecycleService->delete($preference);
                }

                return $lastId;
            });

            if ($nextCursor === null) {
                return;
            }

            $cursor = $nextCursor;
            JitterUtils::pause($this->batchJitterMs);
        }
    }
}
