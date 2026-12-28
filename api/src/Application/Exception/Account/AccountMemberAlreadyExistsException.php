<?php

declare(strict_types=1);

namespace App\Application\Exception\Account;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class AccountMemberAlreadyExistsException extends CodedException
{
    public static function create(): self
    {
        return new self('User is already an account member.', FailureRoleEnum::StateConflict);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::AccountMemberAlreadyExists;
    }
}
