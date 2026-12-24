<?php

declare(strict_types=1);

namespace App\Application\Model\Notification;

use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Utils\Collection\ArrayUtils;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

/**
 * Persistence aggregate — mirrors the single user_notification_preferences row.
 *
 * The stored snapshot maps notification type values to settings; a missing
 * key (e.g. a type added after registration) resolves to the catalog default.
 */
final readonly class NotificationPreferencesModel
{
    /** @param array<string, NotificationPreferenceModel> $preferences */
    public function __construct(
        public string $id,
        public string $ownerId,
        public array $preferences,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }

    public static function default(string $ownerId): self
    {
        $now = new DateTimeImmutable();

        return new self(
            id: UidUtils::generateString(),
            ownerId: $ownerId,
            preferences: ArrayUtils::keyBy(
                NotificationPreferenceModel::defaults(),
                static fn (NotificationPreferenceModel $preference): string => $preference->type->value,
            ),
            createdAt: $now,
            updatedAt: $now,
        );
    }

    /**
     * Full catalog in catalog order: the stored value wins over the default,
     * a missing key resolves to the catalog default.
     *
     * @return list<NotificationPreferenceModel>
     */
    public function resolved(): array
    {
        $resolved = [];

        foreach (NotificationPreferenceModel::defaults() as $default) {
            $resolved[] = $this->preferences[$default->type->value] ?? $default;
        }

        return $resolved;
    }

    public function preferenceFor(NotificationTypeEnum $type): NotificationPreferenceModel
    {
        return $this->preferences[$type->value] ?? NotificationPreferenceModel::defaultFor($type);
    }

    public function withPreference(NotificationPreferenceModel $preference): self
    {
        return new self(
            id: $this->id,
            ownerId: $this->ownerId,
            preferences: [...$this->preferences, $preference->type->value => $preference],
            createdAt: $this->createdAt,
            updatedAt: new DateTimeImmutable(),
        );
    }
}
