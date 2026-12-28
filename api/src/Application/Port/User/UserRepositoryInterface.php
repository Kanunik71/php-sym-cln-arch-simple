<?php

declare(strict_types=1);

namespace App\Application\Port\User;

use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Common\SortModel;
use App\Application\Model\User\Read\UserPaginatedModel;
use App\Application\Model\User\UserFilterCriterionModel;
use App\Application\Model\User\UserModel;
use App\Application\ValueObject\Common\EmailVo;

interface UserRepositoryInterface
{
    public function save(UserModel $user): UserModel;

    public function update(UserModel $user): UserModel;

    public function findById(string $id): ?UserModel;

    /**
     * Finds an active user who is a member of an active account.
     */
    public function findByIdInAccount(string $id, string $accountId): ?UserModel;

    public function findByEmail(EmailVo $email): ?UserModel;

    /**
     * Checks all rows including soft-deleted ones: email is unique table-wide.
     */
    public function existsByEmail(EmailVo $email): bool;

    /**
     * @param list<UserFilterCriterionModel> $criteria
     */
    public function search(
        string $accountId,
        array $criteria,
        PaginationModel $pagination,
        SortModel $sort,
    ): UserPaginatedModel;

    public function delete(UserModel $user): void;

    public function updateLastAccountId(string $userId, ?string $lastAccountId): void;

    public function clearLastAccountIdByAccountId(string $accountId): void;
}
