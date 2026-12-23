<?php

declare(strict_types=1);

namespace App\Application\Policy\User;

final readonly class RegisterUserPolicy
{
    public function canRegister(bool $emailTaken): bool
    {
        return !$emailTaken;
    }
}
