<?php

declare(strict_types=1);

namespace App\Application\Exception\Task;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class UnauthorizedTaskAccessException extends CodedException
{
    public static function create(): self
    {
        return new self('You are not allowed to access this task.', FailureRoleEnum::AccessDenied);
    }

    public static function forPayload(): self
    {
        return new self(
            'You are not allowed to use one of the referenced tasks.',
            FailureRoleEnum::UnprocessablePayload,
        );
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::UnauthorizedTaskAccess;
    }
}
