<?php

declare(strict_types=1);

namespace App\Application\Port\Notification;

use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\NotificationPreferencesModel;

interface NotificationPreferenceRepositoryInterface
{
    public function save(NotificationPreferencesModel $preferences): NotificationPreferencesModel;

    public function findByOwnerId(string $ownerId): ?NotificationPreferencesModel;

    /**
     * Atomically merges catalog defaults (missing keys only) and the submitted
     * updates into the stored snapshot in one UPDATE; returns null when the
     * user has no preferences row.
     *
     * @param list<NotificationPreferenceModel> $defaults
     * @param list<NotificationPreferenceModel> $updates
     */
    public function merge(string $ownerId, array $defaults, array $updates): ?NotificationPreferencesModel;

    public function deleteByOwnerId(string $ownerId): void;
}
