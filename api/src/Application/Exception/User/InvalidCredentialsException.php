<?php

declare(strict_types=1);

namespace App\Application\Exception\User;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class InvalidCredentialsException extends CodedException
{
    public static function create(): self
    {
        return new self('Invalid credentials.', FailureRoleEnum::Unauthenticated);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::InvalidCredentials;
    }
}
