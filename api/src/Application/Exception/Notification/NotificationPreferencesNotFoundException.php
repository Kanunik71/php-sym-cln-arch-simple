<?php

declare(strict_types=1);

namespace App\Application\Exception\Notification;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class NotificationPreferencesNotFoundException extends CodedException
{
    public static function afterGet(string $ownerId): self
    {
        return new self(
            sprintf('Notification preferences for user "%s" not found when requested.', $ownerId),
            FailureRoleEnum::InternalError,
        );
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::NotificationPreferencesNotFound;
    }
}
