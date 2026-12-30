<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Account\Read\AccountViewModel;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\DoctrineIdentityMap;
use App\Infrastructure\Persistence\Doctrine\Entity\AccountEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AccountUserEntity;
use App\Infrastructure\Persistence\Doctrine\Mapper\AccountMapper;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class DoctrineAccountRepository implements AccountRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AccountMapper $mapper,
        private DoctrineIdentityMap $identityMap,
    ) {
    }

    public function save(AccountModel $account): AccountModel
    {
        $entity = $this->findEntity($account->id);
        $entity = $this->mapper->toEntity($account, $entity);
        $this->entityManager->persist($entity);

        return $this->mapper->toModel($entity);
    }

    public function findById(string $id): ?AccountModel
    {
        $entity = $this->findEntity($id);

        return $entity !== null ? $this->mapper->toModel($entity) : null;
    }

    /** @return list<AccountViewModel> */
    public function listViewsByUserId(string $userId): array
    {
        /** @var list<array{0: AccountEntity, role: AccountRoleEnum}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('a, au.'.AccountUserEntity::FIELD_ROLE.' AS role')
            ->from(AccountEntity::class, 'a')
            ->innerJoin(
                AccountUserEntity::class,
                'au',
                'WITH',
                'au.'.AccountUserEntity::FIELD_ACCOUNT_ID.' = a.'.AccountEntity::FIELD_ID,
            )
            ->where('au.'.AccountUserEntity::FIELD_USER_ID.' = :userId')
            ->andWhere('a.'.AccountEntity::FIELD_DELETED_AT.' IS NULL')
            ->orderBy('a.'.AccountEntity::FIELD_CREATED_AT, 'ASC')
            ->addOrderBy('a.'.AccountEntity::FIELD_ID, 'ASC')
            ->setParameter('userId', Uuid::fromString($userId), 'uuid')
            ->getQuery()
            ->getResult();

        $views = [];
        foreach ($rows as $row) {
            $entity = $row[0];
            $views[] = $this->mapper->toViewModel($entity, $row['role']);
        }

        return $views;
    }

    /** @return list<AccountModel> */
    public function listOwnedByUserId(string $userId): array
    {
        /** @var list<AccountEntity> $entities */
        $entities = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(AccountEntity::class, 'a')
            ->where('a.'.AccountEntity::FIELD_OWNER_ID.' = :userId')
            ->andWhere('a.'.AccountEntity::FIELD_DELETED_AT.' IS NULL')
            ->orderBy('a.'.AccountEntity::FIELD_ID, 'ASC')
            ->setParameter('userId', Uuid::fromString($userId), 'uuid')
            ->getQuery()
            ->getResult();

        return array_map(fn (AccountEntity $entity): AccountModel => $this->mapper->toModel($entity), $entities);
    }

    public function findActiveMembership(string $userId, string $accountId): ?AccountMemberModel
    {
        /** @var AccountUserEntity|null $entity */
        $entity = $this->entityManager->createQueryBuilder()
            ->select('au')
            ->from(AccountUserEntity::class, 'au')
            ->innerJoin(
                AccountEntity::class,
                'a',
                'WITH',
                'a.'.AccountEntity::FIELD_ID.' = au.'.AccountUserEntity::FIELD_ACCOUNT_ID,
            )
            ->where('au.'.AccountUserEntity::FIELD_USER_ID.' = :userId')
            ->andWhere('au.'.AccountUserEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->andWhere('a.'.AccountEntity::FIELD_DELETED_AT.' IS NULL')
            ->setParameter('userId', Uuid::fromString($userId), 'uuid')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $entity !== null ? $this->mapper->toMemberModel($entity) : null;
    }

    public function addMember(AccountMemberModel $member): AccountMemberModel
    {
        $entity = $this->mapper->toMemberEntity($member);
        $this->entityManager->persist($entity);

        return $this->mapper->toMemberModel($entity);
    }

    public function removeMember(string $accountId, string $userId): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(AccountUserEntity::class, 'au')
            ->where('au.'.AccountUserEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->andWhere('au.'.AccountUserEntity::FIELD_USER_ID.' = :userId')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->setParameter('userId', Uuid::fromString($userId), 'uuid')
            ->getQuery()
            ->execute();
    }

    public function deleteMembershipsByUserId(string $userId): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(AccountUserEntity::class, 'au')
            ->where('au.'.AccountUserEntity::FIELD_USER_ID.' = :userId')
            ->setParameter('userId', Uuid::fromString($userId), 'uuid')
            ->getQuery()
            ->execute();
    }

    public function deleteAllMembersByAccountId(string $accountId): int
    {
        $deleted = $this->entityManager->createQueryBuilder()
            ->delete(AccountUserEntity::class, 'au')
            ->where('au.'.AccountUserEntity::FIELD_ACCOUNT_ID.' = :accountId')
            ->setParameter('accountId', Uuid::fromString($accountId), 'uuid')
            ->getQuery()
            ->execute();

        return is_int($deleted) ? $deleted : 0;
    }

    public function softDelete(AccountModel $account): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        $sql = strtr(
            'UPDATE {table} SET {deleted_at} = :deletedAt WHERE {id} = :id AND {deleted_at} IS NULL',
            [
                '{table}' => AccountEntity::TABLE,
                '{id}' => AccountEntity::COLUMN_ID,
                '{deleted_at}' => AccountEntity::COLUMN_DELETED_AT,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'deletedAt' => new DateTimeImmutable(),
                'id' => DoctrineUuidUtils::toDatabaseValue($account->id, $platform),
            ],
            [
                'deletedAt' => Types::DATETIME_IMMUTABLE,
                'id' => DoctrineUuidUtils::bindingType(),
            ],
        );

        $this->identityMap->forget(AccountEntity::class, $account->id);
    }

    private function findEntity(string $id): ?AccountEntity
    {
        /** @var AccountEntity|null $entity */
        $entity = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(AccountEntity::class, 'a')
            ->where('a.'.AccountEntity::FIELD_ID.' = :id')
            ->andWhere('a.'.AccountEntity::FIELD_DELETED_AT.' IS NULL')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }
}
