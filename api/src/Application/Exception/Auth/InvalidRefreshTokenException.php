<?php

declare(strict_types=1);

namespace App\Application\Exception\Auth;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class InvalidRefreshTokenException extends CodedException
{
    public static function create(): self
    {
        return new self('Invalid refresh token.', FailureRoleEnum::Unauthenticated);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::InvalidRefreshToken;
    }
}
