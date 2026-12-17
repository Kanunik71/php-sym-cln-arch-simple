<?php

declare(strict_types=1);

namespace App\Application\Service\Notification\Lifecycle;

use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;

final readonly class NotificationPreferenceLifecycleService
{
    public function __construct(
        private NotificationPreferenceRepositoryInterface $preferenceRepository,
    ) {
    }

    public function delete(NotificationPreferenceModel $preference): void
    {
        $this->preferenceRepository->delete($preference);
    }
}
