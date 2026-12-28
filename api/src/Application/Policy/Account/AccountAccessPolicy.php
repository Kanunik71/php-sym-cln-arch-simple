<?php

declare(strict_types=1);

namespace App\Application\Policy\Account;

use App\Application\Enum\Account\AccountRoleEnum;

final class AccountAccessPolicy
{
    public function canManageMembers(AccountRoleEnum $role): bool
    {
        return $role === AccountRoleEnum::Owner || $role === AccountRoleEnum::Admin;
    }

    public function canUpdate(AccountRoleEnum $role): bool
    {
        return $role === AccountRoleEnum::Owner;
    }

    public function canDelete(AccountRoleEnum $role): bool
    {
        return $role === AccountRoleEnum::Owner;
    }

    public function canRemoveMember(AccountRoleEnum $actorRole, AccountRoleEnum $targetRole): bool
    {
        return $this->canManageMembers($actorRole) && $targetRole !== AccountRoleEnum::Owner;
    }
}
