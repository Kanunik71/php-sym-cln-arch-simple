<?php

declare(strict_types=1);

namespace App\Application\Exception\Account;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class AccountOwnerCannotBeRemovedException extends CodedException
{
    public static function create(): self
    {
        return new self('Account owner cannot be removed.', FailureRoleEnum::UnprocessablePayload);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::AccountOwnerCannotBeRemoved;
    }
}
