<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Model\Common\FileItemModel;
use App\Application\Model\Common\PaginationModel;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\IntValueTrait;
use App\Tests\Support\Trait\Tool\SqlQueryCaptureTrait;
use Doctrine\ORM\EntityManagerInterface;

final class DoctrineAssetRepositoryTest extends DatabaseTestCase
{
    use IntValueTrait;
    use SqlQueryCaptureTrait;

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

    public function testFindViewAndDetailAssembleTasksFilesAndOwnerFromBatches(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $activeTask = $this->bed->createActiveTask($accountId, $owner->getId(), 'Active task');
        $finishedTask = $this->bed->createFinishedTask($accountId, $owner->getId(), 'Finished task');
        $firstFile = $this->bed->uploadTmpImage($accountId, $owner->getId(), 'first.jpg');
        $secondFile = $this->bed->uploadTmpImage($accountId, $owner->getId(), 'second.jpg');
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $owner->getId(),
            name: 'Laptop',
            taskIds: [$activeTask->getId(), $finishedTask->getId()],
            imageFileIds: [$secondFile->id, $firstFile->id],
        );
        $this->bed->clear();
        $repository = $this->bed->assetRepository();

        $view = $repository->findView($asset->id, $accountId);

        self::assertNotNull($view);
        self::assertSame($owner->getId(), $view->owner->id);
        self::assertSame('Demo User', $view->owner->displayName);
        self::assertSame($owner->email->toString(), $view->owner->email);
        self::assertFalse($view->owner->deleted);
        self::assertEqualsCanonicalizing([$activeTask->getId(), $finishedTask->getId()], $view->taskIds);
        self::assertTrue($view->inProgress);
        self::assertNotNull($view->mainImage);
        self::assertSame($secondFile->id, $view->mainImage->id);

        $detail = $repository->findDetail($asset->id, $accountId);

        self::assertNotNull($detail);
        self::assertCount(2, $detail->tasks);
        self::assertTrue($detail->inProgress);
        self::assertSame([$secondFile->id, $firstFile->id], array_map(
            static fn (FileItemModel $image): string => $image->id,
            $detail->images,
        ));
    }

    public function testViewUsesTombstoneForDeletedAndMissingOwner(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $deletedOwner = $this->bed->createUser(email: 'deleted-owner@example.com', fname: 'Old', lname: 'Owner');
        $deletedOwnerAsset = $this->bed->createAsset($accountId, $deletedOwner->getId(), 'Deleted owner asset');
        $missingOwnerId = UidUtils::generateString();
        $missingOwnerAsset = $this->bed->createAsset($accountId, $missingOwnerId, 'Missing owner asset');
        $this->bed->run(fn () => $this->bed->userRepository()->delete($deletedOwner));
        $this->bed->clear();
        $repository = $this->bed->assetRepository();

        foreach ([[$deletedOwnerAsset->id, $deletedOwner->getId()], [$missingOwnerAsset->id, $missingOwnerId]] as [$assetId, $ownerId]) {
            $view = $repository->findView($assetId, $accountId);
            self::assertNotNull($view);
            self::assertSame($ownerId, $view->owner->id);
            self::assertSame('Deleted', $view->owner->displayName);
            self::assertNull($view->owner->email);
            self::assertNull($view->owner->avatar);
            self::assertTrue($view->owner->deleted);
        }
    }

    public function testAssetListQueryCountIsFixedRegardlessOfAssetCount(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createActiveTask($accountId, $owner->getId(), 'Task');
        $file = $this->bed->uploadTmpImage($accountId, $owner->getId());
        $this->bed->createAsset(
            $accountId,
            $owner->getId(),
            'First',
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );
        $this->bed->clear();
        $repository = $this->bed->assetRepository();
        $pagination = new PaginationModel(page: 1, perPage: 10);

        $firstStatements = $this->captureSql(
            fn () => $repository->listViewPageByOwnerId($accountId, $owner->getId(), $pagination),
        );

        $this->bed->createAsset(
            $accountId,
            $owner->getId(),
            'Second',
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );
        $this->bed->createAsset(
            $accountId,
            $owner->getId(),
            'Third',
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );
        $this->bed->clear();

        $manyStatements = $this->captureSql(
            fn () => $repository->listViewPageByOwnerId($accountId, $owner->getId(), $pagination),
        );

        self::assertCount(count($firstStatements), $manyStatements);
        self::assertCount(1, preg_grep('/FROM users /', $firstStatements) ?: []);
        self::assertCount(1, preg_grep('/FROM tasks /', $firstStatements) ?: []);
        self::assertCount(1, preg_grep('/FROM asset_file /', $firstStatements) ?: []);

        $taskAssetsStatements = $this->captureSql(
            fn () => $repository->listViewsByTaskId($task->getId(), $accountId),
        );

        self::assertCount(1, preg_grep('/FROM users /', $taskAssetsStatements) ?: []);
        self::assertCount(1, preg_grep('/FROM tasks /', $taskAssetsStatements) ?: []);
    }
}
