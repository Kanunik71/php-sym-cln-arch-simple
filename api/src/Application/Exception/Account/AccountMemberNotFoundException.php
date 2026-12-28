<?php

declare(strict_types=1);

namespace App\Application\Exception\Account;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class AccountMemberNotFoundException extends CodedException
{
    public static function forResource(string $userId): self
    {
        return new self(sprintf('Account member "%s" not found.', $userId), FailureRoleEnum::TargetResourceMissing);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::AccountMemberNotFound;
    }
}
