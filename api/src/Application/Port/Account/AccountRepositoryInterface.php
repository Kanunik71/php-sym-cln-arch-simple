<?php

declare(strict_types=1);

namespace App\Application\Port\Account;

use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Account\Read\AccountViewModel;

interface AccountRepositoryInterface
{
    public function save(AccountModel $account): AccountModel;

    /**
     * Finds an active (not soft-deleted) account.
     */
    public function findById(string $id): ?AccountModel;

    /**
     * Active accounts where the user is a member, ordered by createdAt ASC, id ASC.
     *
     * @return list<AccountViewModel>
     */
    public function listViewsByUserId(string $userId): array;

    /**
     * Active accounts owned by the user.
     *
     * @return list<AccountModel>
     */
    public function listOwnedByUserId(string $userId): array;

    /**
     * Returns the active membership of the user in an active account, or null
     * when the account is missing/deleted or the user is not a member.
     */
    public function findActiveMembership(string $userId, string $accountId): ?AccountMemberModel;

    public function addMember(AccountMemberModel $member): AccountMemberModel;

    public function removeMember(string $accountId, string $userId): void;

    public function deleteMembershipsByUserId(string $userId): void;

    public function deleteAllMembersByAccountId(string $accountId): int;

    public function softDelete(AccountModel $account): void;
}
