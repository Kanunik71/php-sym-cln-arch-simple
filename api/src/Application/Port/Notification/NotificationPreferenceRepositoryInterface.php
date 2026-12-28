<?php

declare(strict_types=1);

namespace App\Application\Port\Notification;

use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\NotificationPreferencesModel;

interface NotificationPreferenceRepositoryInterface
{
    public function save(NotificationPreferencesModel $preferences): NotificationPreferencesModel;

    public function findByOwnerId(string $ownerId, string $accountId): ?NotificationPreferencesModel;

    /**
     * Atomically merges catalog defaults and updates into the (owner, account) snapshot.
     *
     * @param list<NotificationPreferenceModel> $defaults
     * @param list<NotificationPreferenceModel> $updates
     */
    public function merge(
        string $ownerId,
        string $accountId,
        array $defaults,
        array $updates,
    ): ?NotificationPreferencesModel;

    public function deleteByOwnerIdAndAccountId(string $ownerId, string $accountId): void;

    public function deleteAllForAccount(string $accountId): void;

    public function deleteAllForUser(string $ownerId): void;
}
