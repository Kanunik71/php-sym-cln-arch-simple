<?php

declare(strict_types=1);

namespace App\Application\Exception\Account;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class AccountNotFoundException extends CodedException
{
    public static function forResource(string $id): self
    {
        return new self(sprintf('Account with id "%s" not found.', $id), FailureRoleEnum::TargetResourceMissing);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::AccountNotFound;
    }
}
