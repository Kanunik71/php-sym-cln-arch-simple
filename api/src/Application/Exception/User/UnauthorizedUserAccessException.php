<?php

declare(strict_types=1);

namespace App\Application\Exception\User;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class UnauthorizedUserAccessException extends CodedException
{
    public static function create(): self
    {
        return new self('You are not allowed to access this user.', FailureRoleEnum::AccessDenied);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::UnauthorizedUserAccess;
    }
}
