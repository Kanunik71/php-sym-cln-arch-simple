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

    /**
     * Updates an existing user row; never inserts. A missing row is an error
     * (concurrent delete), so an update cannot resurrect a deleted user.
     */
    public function update(UserModel $user): UserModel;

    public function findById(string $id): ?UserModel;

    public function findByEmail(EmailVo $email): ?UserModel;

    /**
     * Checks all rows including soft-deleted ones: email is unique table-wide.
     */
    public function existsByEmail(EmailVo $email): bool;

    /**
     * @param list<string> $ids
     *
     * @return list<UserModel>
     */
    public function listByIds(array $ids): array;

    /**
     * @param list<UserFilterCriterionModel> $criteria
     */
    public function search(
        array $criteria,
        PaginationModel $pagination,
        SortModel $sort,
    ): UserPaginatedModel;

    /**
     * Soft-deletes an active user row: the row stays until the background
     * cleanup removes the user's aggregates and then the row itself.
     */
    public function delete(UserModel $user): void;

    /**
     * Keyset batch of soft-deleted user ids, ordered by id ascending.
     *
     * @return list<string>
     */
    public function listDeletedIdsBatch(string $cursor, int $limit): array;

    /**
     * Hard-deletes a soft-deleted user row after its aggregates are cleaned.
     */
    public function deletePermanently(string $id): void;
}
