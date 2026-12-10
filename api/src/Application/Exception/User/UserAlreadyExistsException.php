<?php

declare(strict_types=1);

namespace App\Application\Exception\User;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class UserAlreadyExistsException extends CodedException
{
    public static function withEmail(string $email): self
    {
        return new self(sprintf('User with email "%s" already exists.', $email), FailureRoleEnum::StateConflict);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::UserAlreadyExists;
    }
}
