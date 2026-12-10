<?php

declare(strict_types=1);

namespace App\Application\Exception\TaskGroup;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class UnauthorizedTaskGroupAccessException extends CodedException
{
    public static function create(): self
    {
        return new self('You are not allowed to access this task group.', FailureRoleEnum::AccessDenied);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::UnauthorizedTaskGroupAccess;
    }
}
