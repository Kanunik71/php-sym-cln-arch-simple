<?php

declare(strict_types=1);

namespace App\Application\Service\Notification\Lifecycle;

use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;

final readonly class NotificationPreferenceLifecycleService
{
    public function __construct(
        private NotificationPreferenceRepositoryInterface $preferenceRepository,
    ) {
    }

    public function createDefaults(string $ownerId): void
    {
        $this->preferenceRepository->save(NotificationPreferencesModel::default($ownerId));
    }

    public function deleteByOwnerId(string $ownerId): void
    {
        $this->preferenceRepository->deleteByOwnerId($ownerId);
    }
}
