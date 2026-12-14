<?php

declare(strict_types=1);

namespace App\Application\Policy\User;

use App\Application\Exception\User\UserAlreadyExistsException;
use App\Application\ValueObject\Common\EmailVo;

final readonly class RegisterUserPolicy
{
    public function assertEmailAvailable(EmailVo $email, bool $taken): void
    {
        if ($taken) {
            throw UserAlreadyExistsException::withEmail($email->toString());
        }
    }
}
