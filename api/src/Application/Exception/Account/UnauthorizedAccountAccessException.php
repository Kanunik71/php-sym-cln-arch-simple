<?php

declare(strict_types=1);

namespace App\Application\Exception\Account;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class UnauthorizedAccountAccessException extends CodedException
{
    public static function create(): self
    {
        return new self('Account access is denied.', FailureRoleEnum::AccessDenied);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::UnauthorizedAccountAccess;
    }
}
