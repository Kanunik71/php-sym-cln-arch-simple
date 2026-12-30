<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\IntValueTrait;
use Doctrine\ORM\EntityManagerInterface;

final class DoctrineAssetRepositoryTest extends DatabaseTestCase
{
    use IntValueTrait;

    public function testDeleteByIdsSoftDeletesOnlyGivenAssets(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $other = $this->bed->createUser();
        $this->bed->addAccountMember($accountId, $other->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Task');
        $first = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'First',
            taskIds: [$task->getId()],
        );
        $second = $this->bed->createAsset(accountId: $accountId, ownerId: $user->getId(), name: 'Second');
        $foreign = $this->bed->createAsset(accountId: $accountId, ownerId: $other->getId(), name: 'Foreign');
        $otherAccount = $this->bed->createAsset(accountId: $otherAccountId, ownerId: $user->getId(), name: 'Other');

        $this->bed->run(function () use ($first, $second): void {
            $this->bed->assetRepository()->deleteByIds([
                $first->id,
                $second->id,
                UidUtils::nil(),
            ]);
        });

        $this->bed->clear();
        self::assertNull($this->bed->findAssetById($first->id, $accountId));
        self::assertNull($this->bed->findAssetById($second->id, $accountId));
        self::assertNotNull($this->bed->findAssetById($foreign->id, $accountId));
        self::assertNotNull($this->bed->findAssetById($otherAccount->id, $otherAccountId));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $deletedAt = $connection->fetchOne(
            strtr(
                'SELECT {deleted_at} FROM {table} WHERE {id} = :id',
                [
                    '{deleted_at}' => AssetEntity::COLUMN_DELETED_AT,
                    '{table}' => AssetEntity::TABLE,
                    '{id}' => AssetEntity::COLUMN_ID,
                ],
            ),
            ['id' => DoctrineUuidUtils::toDatabaseValue($first->id, $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );
        self::assertNotNull($deletedAt);
        $version = $connection->fetchOne(
            strtr(
                'SELECT {version} FROM {table} WHERE {id} = :id',
                [
                    '{version}' => AssetEntity::COLUMN_VERSION,
                    '{table}' => AssetEntity::TABLE,
                    '{id}' => AssetEntity::COLUMN_ID,
                ],
            ),
            ['id' => DoctrineUuidUtils::toDatabaseValue($first->id, $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );
        self::assertSame(2, self::intValue($version));
    }

    public function testScopesLookupsAndListsByAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountA = $this->bed->createAccountFor($user->getId());
        $accountB = $this->bed->createAccountFor($user->getId(), 'Second account');
        $assetA = $this->bed->createAsset(accountId: $accountA, ownerId: $user->getId(), name: 'A');
        $assetB = $this->bed->createAsset(accountId: $accountB, ownerId: $user->getId(), name: 'B');
        $repository = $this->bed->assetRepository();

        self::assertNotNull($repository->findById($assetA->id, $accountA));
        self::assertNull($repository->findById($assetA->id, $accountB));
        self::assertNull($repository->findView($assetA->id, $accountB));
        self::assertNull($repository->findDetail($assetA->id, $accountB));
        self::assertCount(1, $repository->listByOwnerId($accountA, $user->getId()));
        self::assertSame($assetA->id, $repository->listByOwnerId($accountA, $user->getId())[0]->id);
        self::assertSame($assetB->id, $repository->listByOwnerId($accountB, $user->getId())[0]->id);
    }
}
