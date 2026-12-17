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
     * Pessimistic row lock FOR UPDATE inside the current transaction: the user
     * is about to be modified/deleted. Conflicting writers wait until
     * commit/rollback. Missing ids are absent from the result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, UserModel> map keyed by user id
     */
    public function lockForUpdateByIds(array $ids): array;

    /**
     * Pessimistic key-share row lock FOR KEY SHARE inside the current
     * transaction: the user is only referenced; ordinary updates are not
     * blocked, but delete/PK update waits. Missing ids are absent from the
     * result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, UserModel> map keyed by user id
     */
    public function lockForKeyShareByIds(array $ids): array;

    public function delete(UserModel $user): void;
}
