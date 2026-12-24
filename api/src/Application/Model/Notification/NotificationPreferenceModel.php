<?php

declare(strict_types=1);

namespace App\Application\Model\Notification;

use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Exception\ValidationException;

/**
 * Persistence item of a user's notification settings snapshot
 * ("type": {"enabled": bool, "channels": [...]} in preferences JSONB).
 */
final readonly class NotificationPreferenceModel
{
    /** @var list<NotificationChannelEnum> */
    public array $channels;

    /**
     * Channels are canonicalized: no duplicates, fixed catalog order (email, sms).
     *
     * @param list<NotificationChannelEnum> $channels
     */
    public function __construct(
        public NotificationTypeEnum $type,
        public bool $enabled,
        array $channels,
    ) {
        if ($type->isTransactional()) {
            throw new ValidationException('Transactional notification types cannot have preferences.');
        }

        $normalized = [];

        foreach (NotificationChannelEnum::cases() as $channel) {
            if (in_array($channel, $channels, true)) {
                $normalized[] = $channel;
            }
        }

        $this->channels = $normalized;
    }

    /** @return list<self> */
    public static function defaults(): array
    {
        return [
            new self(
                type: NotificationTypeEnum::UserUpdated,
                enabled: true,
                channels: [NotificationChannelEnum::Email, NotificationChannelEnum::Sms],
            ),
        ];
    }

    public static function defaultFor(NotificationTypeEnum $type): self
    {
        foreach (self::defaults() as $default) {
            if ($default->type === $type) {
                return $default;
            }
        }

        throw new ValidationException(sprintf('Notification type "%s" is transactional and cannot be configured.', $type->value));
    }
}
