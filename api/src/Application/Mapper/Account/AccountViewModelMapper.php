<?php

declare(strict_types=1);

namespace App\Application\Mapper\Account;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Account\Read\AccountMemberViewModel;
use App\Application\Model\Account\Read\AccountViewModel;
use App\Shared\Utils\DateUtils;

final class AccountViewModelMapper
{
    public static function fromModel(AccountModel $account, AccountRoleEnum $role): AccountViewModel
    {
        return new AccountViewModel(
            id: $account->id,
            name: $account->name,
            ownerId: $account->ownerId,
            role: $role,
            createdAt: DateUtils::toAtom($account->createdAt),
            updatedAt: DateUtils::toAtom($account->updatedAt),
        );
    }

    public static function fromMember(
        AccountMemberModel $member,
        string $email,
    ): AccountMemberViewModel {
        return new AccountMemberViewModel(
            userId: $member->userId,
            email: $email,
            role: $member->role,
            createdAt: DateUtils::toAtom($member->createdAt),
        );
    }
}
