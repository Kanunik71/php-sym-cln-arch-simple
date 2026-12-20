<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Query\File;

use App\Infrastructure\Persistence\Doctrine\Entity\FileUploadEntity;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Loads FileUploadEntity root only — ownerId is a scalar column.
 */
final readonly class FileUploadEntityFetcher
{
    private const ALIAS = 'fu';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?FileUploadEntity
    {
        /** @var FileUploadEntity|null $entity */
        $entity = $this->baseQuery()
            ->where(self::ALIAS.'.'.FileUploadEntity::FIELD_ID.' = :id')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $entity;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<FileUploadEntity>
     */
    public function lockForUpdateByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $qb = $this->baseQuery();
        $orX = $qb->expr()->orX();

        foreach ($ids as $index => $id) {
            $param = 'lockId'.$index;
            $orX->add(self::ALIAS.'.'.FileUploadEntity::FIELD_ID.' = :'.$param);
            $qb->setParameter($param, Uuid::fromString($id), 'uuid');
        }

        /** @var list<FileUploadEntity> $entities */
        $entities = $qb
            ->where($orX)
            ->orderBy(self::ALIAS.'.'.FileUploadEntity::FIELD_ID, 'ASC')
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult();

        return $entities;
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select(self::ALIAS)
            ->from(FileUploadEntity::class, self::ALIAS);
    }
}
