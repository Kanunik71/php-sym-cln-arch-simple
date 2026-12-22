<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\User\UserSortFieldEnum;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Common\SortModel;
use App\Application\Model\User\Read\UserPaginatedModel;
use App\Application\Model\User\UserFilterCriterionModel;
use App\Application\Model\User\UserModel;
use App\Application\Port\User\UserLockInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\ValueObject\Common\EmailVo;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\UserMapper;
use App\Infrastructure\Persistence\Doctrine\Query\Common\DoctrinePaginationApplier;
use App\Infrastructure\Persistence\Doctrine\Query\User\UserEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Query\User\UserListCriteriaApplier;
use App\Infrastructure\Persistence\Doctrine\Query\User\UserSortFieldDoctrineMap;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineUserRepository implements UserRepositoryInterface, UserLockInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserMapper $userMapper,
        private UserEntityFetcher $userEntityFetcher,
        private UserListCriteriaApplier $userListCriteriaApplier,
        private DoctrinePaginationApplier $paginationApplier,
    ) {
    }

    public function save(UserModel $user): UserModel
    {
        $entity = $this->userEntityFetcher->findById($user->id);

        $entity = $this->userMapper->toEntity($user, $entity);
        $this->entityManager->persist($entity);

        return $this->userMapper->toModel($entity);
    }

    public function update(UserModel $user): UserModel
    {
        $entity = $this->userEntityFetcher->findById($user->id)
            ?? throw UserNotFoundException::forResource($user->id);

        $entity = $this->userMapper->toEntity($user, $entity);
        $this->entityManager->persist($entity);

        return $this->userMapper->toModel($entity);
    }

    public function findById(string $id): ?UserModel
    {
        $entity = $this->userEntityFetcher->findById($id);

        return $entity !== null ? $this->userMapper->toModel($entity) : null;
    }

    public function findByEmail(EmailVo $email): ?UserModel
    {
        $entity = $this->userEntityFetcher->findByEmail($email->toString());

        return $entity !== null ? $this->userMapper->toModel($entity) : null;
    }

    public function existsByEmail(EmailVo $email): bool
    {
        return $this->userEntityFetcher->existsByEmail($email->toString());
    }

    public function listByIds(array $ids): array
    {
        return $this->userMapper->toModelArray($this->userEntityFetcher->listByIds($ids));
    }

    public function lockForUpdateByIds(array $ids): array
    {
        return $this->userMapper->toModelMap($this->userEntityFetcher->lockForUpdateByIds($ids));
    }

    public function lockForKeyShareByIds(array $ids): array
    {
        return $this->userMapper->toModelMap($this->userEntityFetcher->lockForKeyShareByIds($ids));
    }

    /**
     * @param list<UserFilterCriterionModel> $criteria
     */
    public function search(
        array $criteria,
        PaginationModel $pagination,
        SortModel $sort,
    ): UserPaginatedModel {
        $alias = $this->userEntityFetcher->rootAlias();
        $qb = $this->userEntityFetcher->createListQueryBuilder();

        $this->userListCriteriaApplier->apply($qb, $criteria, $alias);

        $countQb = $this->userEntityFetcher->createListQueryBuilder()
            ->select('COUNT(DISTINCT '.$alias.'.'.UserEntity::FIELD_ID.')');
        $this->userListCriteriaApplier->apply($countQb, $criteria, $alias);
        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        $fieldEnum = UserSortFieldEnum::from($sort->field);

        $this->paginationApplier->applySort(
            $qb,
            UserSortFieldDoctrineMap::path($fieldEnum, $alias),
            $sort->direction,
        );
        $this->paginationApplier->applyLimit($qb, $pagination);

        /** @var list<UserEntity> $entities */
        $entities = $qb->getQuery()->getResult();

        return new UserPaginatedModel(
            items: $this->userMapper->toModelArray($entities),
            total: $total,
        );
    }

    public function delete(UserModel $user): void
    {
        $entity = $this->userEntityFetcher->findById($user->id);

        if ($entity === null) {
            return;
        }

        $entity->markDeleted(new DateTimeImmutable());
        $this->entityManager->persist($entity);
    }

    public function listDeletedIdsBatch(string $cursor, int $limit): array
    {
        return array_map(
            static fn (UserEntity $entity): string => UidUtils::toString($entity->getId()),
            $this->userEntityFetcher->listDeletedBatch($cursor, $limit),
        );
    }

    public function deletePermanently(string $id): void
    {
        $entity = $this->userEntityFetcher->findDeletedById($id);

        if ($entity === null) {
            return;
        }

        $this->entityManager->remove($entity);
    }
}
