<?php

declare(strict_types=1);

namespace App\Application\Enum\Account;

enum AccountRoleEnum: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Member = 'member';
}
