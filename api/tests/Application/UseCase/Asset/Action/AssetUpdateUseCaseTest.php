<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Asset\AssetUpdateConflictException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\UseCase\Asset\Action\AssetCreateUseCase;
use App\Application\UseCase\Asset\Action\AssetUpdateUseCase;
use App\Application\UseCase\File\Action\FileDeleteUnreferencedUseCase;
use App\Application\ValueObject\Common\MoneyVo;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsAssetModelTrait;
use App\Tests\Support\Trait\Tool\SqlQueryCaptureTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use LogicException;
use PDO;

final class AssetUpdateUseCaseTest extends DatabaseTestCase
{
    use AssertsAssetModelTrait;
    use SqlQueryCaptureTrait;

    public function testUpdatesAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $user->getId(), 'Laptop', 999.99);

        $updateAsset = $this->bed->get(AssetUpdateUseCase::class);

        $result = $updateAsset->execute(
            new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99)),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );

        $this->assertSame('Desktop', $result->name);
        $this->assertSame(1299.99, $result->price);

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id, $accountId);
        $this->assertNotNull($persisted);
        $this->assertAssetModelMatches($persisted, $result, [$task->getId()]);
    }

    public function testLocksAssetRootBeforeExistingImageRows(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $first = $this->bed->uploadTmpImage($accountId, $user->getId());
        $second = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Laptop',
            imageFileIds: [$first->id, $second->id],
        );

        $updateAsset = $this->bed->get(AssetUpdateUseCase::class);

        $statements = $this->captureSql(fn () => $updateAsset->execute(
            new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99), imageFileIds: [$second->id]),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        ));

        $this->assertSqlOrder($statements, [
            'UPDATE assets',
            'UPDATE asset_file',
            'DELETE FROM asset_file',
        ]);
    }

    public function testKeepsImageSharedWithAnotherAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $createAsset = $this->bed->get(AssetCreateUseCase::class);
        $first = $this->createAssetWithImage($createAsset, $accountId, $user->getId(), 'Laptop', $file->id);
        $second = $this->createAssetWithImage($createAsset, $accountId, $user->getId(), 'Phone', $file->id);

        $this->bed->get(AssetUpdateUseCase::class)->execute(
            new AssetUpdateModel(name: $first->name, price: new MoneyVo($first->price), imageFileIds: []),
            userId: $user->getId(),
            assetId: $first->id,
            accountId: $accountId,
        );
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);

        $this->bed->clear();
        self::assertNotNull($this->bed->findFileById($file->id));
        self::assertSame([$file->id], $this->bed->assetImageLink()->listImageFileIds($second->id));
        self::assertSame([], $this->bed->assetImageLink()->listImageFileIds($first->id));
    }

    public function testSoftDeletesImageWhenNoOtherAggregateReferencesIt(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $createAsset = $this->bed->get(AssetCreateUseCase::class);
        $first = $this->createAssetWithImage($createAsset, $accountId, $user->getId(), 'Laptop', $file->id);
        $second = $this->createAssetWithImage($createAsset, $accountId, $user->getId(), 'Phone', $file->id);
        $updateAsset = $this->bed->get(AssetUpdateUseCase::class);

        $updateAsset->execute(
            new AssetUpdateModel(name: $first->name, price: new MoneyVo($first->price), imageFileIds: []),
            userId: $user->getId(),
            assetId: $first->id,
            accountId: $accountId,
        );
        $updateAsset->execute(
            new AssetUpdateModel(name: $second->name, price: new MoneyVo($second->price), imageFileIds: []),
            userId: $user->getId(),
            assetId: $second->id,
            accountId: $accountId,
        );
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);

        $this->bed->clear();
        self::assertNull($this->bed->findFileById($file->id));

        $storage = $this->bed->get(FileStorageInterface::class);
        $storageKey = FileModel::storageKey($file->id);
        self::assertTrue($storage->exists($storageKey), 'Soft delete keeps the object until retention purge.');

        $this->bed->relayOutbox();
        self::assertTrue($storage->exists($storageKey));
    }

    public function testReturnsNewMainImageAndKeepsRequestedImageOrder(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $first = $this->bed->uploadTmpImage($accountId, $user->getId());
        $second = $this->bed->uploadTmpImage($accountId, $user->getId());
        $third = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Laptop',
            imageFileIds: [$first->id, $second->id],
        );
        $updateAsset = $this->bed->get(AssetUpdateUseCase::class);

        $swapped = $updateAsset->execute(
            new AssetUpdateModel(
                name: $asset->name,
                price: $asset->price,
                imageFileIds: [$second->id, $first->id],
            ),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );

        self::assertNotNull($swapped->mainImage);
        self::assertSame($second->id, $swapped->mainImage->id);
        self::assertSame([$second->id, $first->id], $this->bed->assetImageLink()->listImageFileIds($asset->id));

        $withNewMain = $updateAsset->execute(
            new AssetUpdateModel(
                name: $asset->name,
                price: $asset->price,
                imageFileIds: [$third->id, $second->id],
            ),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );

        self::assertNotNull($withNewMain->mainImage);
        self::assertSame($third->id, $withNewMain->mainImage->id);

        $this->bed->clear();
        self::assertSame([$third->id, $second->id], $this->bed->assetImageLink()->listImageFileIds($asset->id));
        $detail = $this->bed->assetRepository()->findDetail($asset->id, $accountId);
        self::assertNotNull($detail);
        self::assertSame($third->id, $detail->images[0]->id);
        self::assertSame($second->id, $detail->images[1]->id);
    }

    public function testChecksOwnerOnlyForAddedImagesAndKeepsExistingForeignImage(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $foreignFile = $this->bed->uploadTmpImage($accountId, $otherUser->getId());
        $ownFile = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Laptop',
            imageFileIds: [$foreignFile->id],
        );

        $result = $this->bed->get(AssetUpdateUseCase::class)->execute(
            new AssetUpdateModel(
                name: 'Desktop',
                price: new MoneyVo(1299.99),
                imageFileIds: [$foreignFile->id, $ownFile->id],
            ),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );

        self::assertSame('Desktop', $result->name);
        self::assertNotNull($result->mainImage);
        self::assertSame($foreignFile->id, $result->mainImage->id);

        $this->bed->clear();
        self::assertSame(
            [$foreignFile->id, $ownFile->id],
            $this->bed->assetImageLink()->listImageFileIds($asset->id),
        );
    }

    public function testRejectsNewForeignImageFileBeforeUpdate(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $foreignFile = $this->bed->uploadTmpImage($accountId, $otherUser->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Laptop',
        );

        try {
            $this->bed->get(AssetUpdateUseCase::class)->execute(
                new AssetUpdateModel(
                    name: 'Desktop',
                    price: new MoneyVo(1299.99),
                    imageFileIds: [$foreignFile->id],
                ),
                userId: $user->getId(),
                assetId: $asset->id,
                accountId: $accountId,
            );
            self::fail('Attach of a foreign image must fail.');
        } catch (UnauthorizedFileAccessException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id, $accountId);
        self::assertNotNull($persisted);
        self::assertSame('Laptop', $persisted->name);
        self::assertSame([], $this->bed->assetImageLink()->listImageFileIds($asset->id));
    }

    public function testRejectsSoftDeletedImageFileBeforeUpdate(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $user->getId(), name: 'Laptop');
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $this->bed->run(fn () => $this->bed->fileRepository()->delete($file));

        try {
            $this->bed->get(AssetUpdateUseCase::class)->execute(
                new AssetUpdateModel(
                    name: 'Desktop',
                    price: new MoneyVo(1299.99),
                    imageFileIds: [$file->id],
                ),
                userId: $user->getId(),
                assetId: $asset->id,
                accountId: $accountId,
            );
            self::fail('Attach of a deleted file must fail.');
        } catch (FileNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id, $accountId);
        self::assertNotNull($persisted);
        self::assertSame('Laptop', $persisted->name);
        self::assertSame([], $this->bed->assetImageLink()->listImageFileIds($asset->id));
    }

    public function testRetriesOnOptimisticLockAndAppliesUpdateAfterConflict(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $first = $this->bed->uploadTmpImage($accountId, $user->getId());
        $second = $this->bed->uploadTmpImage($accountId, $user->getId());
        $third = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Laptop',
            imageFileIds: [$first->id, $second->id],
        );

        $entityManager = $this->bed->get(EntityManagerInterface::class);
        $pdo = $this->openExternalPdo($entityManager->getConnection());
        $attempts = 0;
        $listener = function (OnFlushEventArgs $args) use (&$attempts, $pdo, $asset, $second, $third): void {
            ++$attempts;

            if ($attempts > 1) {
                return;
            }

            $pdo->beginTransaction();
            $this->executeExternal($pdo, strtr(
                'UPDATE {table} SET name = :name, {version} = {version} + 1 WHERE {id} = CAST(:id AS UUID)',
                [
                    '{table}' => AssetEntity::TABLE,
                    '{version}' => AssetEntity::COLUMN_VERSION,
                    '{id}' => AssetEntity::COLUMN_ID,
                ],
            ), ['name' => 'Concurrent', 'id' => $asset->id]);
            $this->executeExternal($pdo, strtr(
                'DELETE FROM {table} WHERE {asset_id} = CAST(:assetId AS UUID) AND {file_id} = CAST(:fileId AS UUID)',
                [
                    '{table}' => AssetFileEntity::TABLE,
                    '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                    '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                ],
            ), ['assetId' => $asset->id, 'fileId' => $second->id]);
            $this->executeExternal($pdo, strtr(
                'INSERT INTO {table} ({asset_id}, {file_id}, {position}) VALUES (CAST(:assetId AS UUID), CAST(:fileId AS UUID), :position)',
                [
                    '{table}' => AssetFileEntity::TABLE,
                    '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                    '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                    '{position}' => AssetFileEntity::COLUMN_POSITION,
                ],
            ), ['assetId' => $asset->id, 'fileId' => $third->id, 'position' => 1]);
            $pdo->commit();
        };
        $entityManager->getEventManager()->addEventListener(Events::onFlush, $listener);

        try {
            $result = $this->bed->get(AssetUpdateUseCase::class)->execute(
                new AssetUpdateModel(
                    name: 'Desktop',
                    price: new MoneyVo(1299.99),
                    imageFileIds: [$second->id],
                ),
                userId: $user->getId(),
                assetId: $asset->id,
                accountId: $accountId,
            );
        } finally {
            $entityManager->getEventManager()->removeEventListener(Events::onFlush, $listener);
        }

        self::assertSame(2, $attempts);
        self::assertSame('Desktop', $result->name);
        self::assertSame(1299.99, $result->price);
        self::assertNotNull($result->mainImage);
        self::assertSame($second->id, $result->mainImage->id);

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id, $accountId);
        self::assertNotNull($persisted);
        self::assertSame('Desktop', $persisted->name);
        self::assertSame(1299.99, $persisted->price->toFloat());
        self::assertSame([$second->id], $this->bed->assetImageLink()->listImageFileIds($asset->id));
        self::assertSame(2, $this->bed->outboxRowsCount());
    }

    public function testExhaustsRetriesOnPersistentOptimisticLockAndReturnsConflict(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $first = $this->bed->uploadTmpImage($accountId, $user->getId());
        $second = $this->bed->uploadTmpImage($accountId, $user->getId());
        $third = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Laptop',
            imageFileIds: [$first->id, $second->id],
        );

        $entityManager = $this->bed->get(EntityManagerInterface::class);
        $pdo = $this->openExternalPdo($entityManager->getConnection());
        $attempts = 0;
        $listener = function (OnFlushEventArgs $args) use (&$attempts, $pdo, $asset, $second, $third): void {
            ++$attempts;
            $pdo->beginTransaction();

            if ($attempts === 1) {
                $this->executeExternal($pdo, strtr(
                    'UPDATE {table} SET name = :name, {version} = {version} + 1 WHERE {id} = CAST(:id AS UUID)',
                    [
                        '{table}' => AssetEntity::TABLE,
                        '{version}' => AssetEntity::COLUMN_VERSION,
                        '{id}' => AssetEntity::COLUMN_ID,
                    ],
                ), ['name' => 'Concurrent', 'id' => $asset->id]);
                $this->executeExternal($pdo, strtr(
                    'DELETE FROM {table} WHERE {asset_id} = CAST(:assetId AS UUID) AND {file_id} = CAST(:fileId AS UUID)',
                    [
                        '{table}' => AssetFileEntity::TABLE,
                        '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                        '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                    ],
                ), ['assetId' => $asset->id, 'fileId' => $second->id]);
                $this->executeExternal($pdo, strtr(
                    'INSERT INTO {table} ({asset_id}, {file_id}, {position}) VALUES (CAST(:assetId AS UUID), CAST(:fileId AS UUID), :position)',
                    [
                        '{table}' => AssetFileEntity::TABLE,
                        '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                        '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                        '{position}' => AssetFileEntity::COLUMN_POSITION,
                    ],
                ), ['assetId' => $asset->id, 'fileId' => $third->id, 'position' => 1]);
            } else {
                $this->executeExternal($pdo, strtr(
                    'UPDATE {table} SET {version} = {version} + 1 WHERE {id} = CAST(:id AS UUID)',
                    [
                        '{table}' => AssetEntity::TABLE,
                        '{version}' => AssetEntity::COLUMN_VERSION,
                        '{id}' => AssetEntity::COLUMN_ID,
                    ],
                ), ['id' => $asset->id]);
            }

            $pdo->commit();
        };
        $entityManager->getEventManager()->addEventListener(Events::onFlush, $listener);

        try {
            $this->bed->get(AssetUpdateUseCase::class)->execute(
                new AssetUpdateModel(
                    name: 'Desktop',
                    price: new MoneyVo(1299.99),
                    imageFileIds: [$second->id],
                ),
                userId: $user->getId(),
                assetId: $asset->id,
                accountId: $accountId,
            );
            self::fail('An optimistic lock conflict must be returned after all retries are exhausted.');
        } catch (AssetUpdateConflictException $exception) {
            self::assertSame(FailureRoleEnum::StateConflict, $exception->getRole());
            self::assertSame(ErrorCodeEnum::AssetUpdateConflict, $exception->getCodeId());
        } finally {
            $entityManager->getEventManager()->removeEventListener(Events::onFlush, $listener);
        }

        self::assertSame(4, $attempts);
        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id, $accountId);
        self::assertNotNull($persisted);
        self::assertSame('Concurrent', $persisted->name);
        self::assertSame(100.0, $persisted->price->toFloat());
        self::assertSame([$first->id, $third->id], $this->bed->assetImageLink()->listImageFileIds($asset->id));
        self::assertSame(0, $this->bed->outboxRowsCount());
    }

    public function testRetriesOnConcurrentSoftDeleteThenReturnsNotFound(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $user->getId(), name: 'Laptop');

        $entityManager = $this->bed->get(EntityManagerInterface::class);
        $pdo = $this->openExternalPdo($entityManager->getConnection());
        $attempts = 0;
        $listener = function (OnFlushEventArgs $args) use (&$attempts, $pdo, $asset): void {
            ++$attempts;
            $pdo->beginTransaction();
            $this->executeExternal($pdo, strtr(
                'UPDATE {table} SET {deleted_at} = NOW(), {version} = {version} + 1 WHERE {id} = CAST(:id AS UUID)',
                [
                    '{table}' => AssetEntity::TABLE,
                    '{deleted_at}' => AssetEntity::COLUMN_DELETED_AT,
                    '{version}' => AssetEntity::COLUMN_VERSION,
                    '{id}' => AssetEntity::COLUMN_ID,
                ],
            ), ['id' => $asset->id]);
            $pdo->commit();
        };
        $entityManager->getEventManager()->addEventListener(Events::onFlush, $listener);

        try {
            $this->bed->get(AssetUpdateUseCase::class)->execute(
                new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99)),
                userId: $user->getId(),
                assetId: $asset->id,
                accountId: $accountId,
            );
            self::fail('Update of a concurrently soft-deleted asset must fail.');
        } catch (AssetNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::TargetResourceMissing, $exception->getRole());
            self::assertSame(ErrorCodeEnum::AssetNotFound, $exception->getCodeId());
        } finally {
            $entityManager->getEventManager()->removeEventListener(Events::onFlush, $listener);
        }

        self::assertSame(1, $attempts);
        $this->bed->clear();
        self::assertNull($this->bed->findAssetById($asset->id, $accountId));
        self::assertSame(0, $this->bed->outboxRowsCount());
    }

    public function testDoesNotFindAssetFromAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $asset = $this->bed->createAsset(accountId: $otherAccountId, ownerId: $user->getId(), name: 'Laptop');

        $this->expectException(AssetNotFoundException::class);

        $this->bed->get(AssetUpdateUseCase::class)->execute(
            new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(100.0)),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function executeExternal(PDO $pdo, string $sql, array $params): void
    {
        $statement = $pdo->prepare($sql);

        if ($statement === false) {
            throw new LogicException('Failed to prepare external SQL statement.');
        }

        $statement->execute($params);
    }

    private function openExternalPdo(Connection $connection): PDO
    {
        $params = $connection->getParams();
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $params['host'] ?? '127.0.0.1',
            $params['port'] ?? 5432,
            $params['dbname'] ?? '',
        );

        return new PDO(
            $dsn,
            $params['user'] ?? '',
            $params['password'] ?? '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    private function createAssetWithImage(
        AssetCreateUseCase $createAsset,
        string $accountId,
        string $userId,
        string $name,
        string $fileId,
    ): AssetViewModel {
        return $createAsset->execute(
            new AssetCreateModel(
                name: $name,
                price: new MoneyVo(100.0),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$fileId],
            ),
            userId: $userId,
            accountId: $accountId,
        );
    }
}
