<?php

declare(strict_types=1);

namespace App\Application\Exception\User;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class UserNotFoundException extends CodedException
{
    public static function forResource(string $id): self
    {
        return new self(sprintf('User with id "%s" not found.', $id), FailureRoleEnum::TargetResourceMissing);
    }

    public static function forPayload(string $id): self
    {
        return new self(sprintf('Referenced user with id "%s" not found.', $id), FailureRoleEnum::UnprocessablePayload);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::UserNotFound;
    }
}
