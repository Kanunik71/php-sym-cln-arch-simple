<?php

declare(strict_types=1);

namespace App\Application\UseCase\Notification\Action;

use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Notification\Lifecycle\NotificationPreferenceLifecycleService;

final readonly class NotificationPreferenceDeleteOwnedByUserUseCase
{
    public function __construct(
        private NotificationPreferenceLifecycleService $preferenceLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId): void
    {
        $this->transactionManager->run(function () use ($userId): void {
            $this->preferenceLifecycleService->deleteByOwnerId($userId);
        });
    }
}
