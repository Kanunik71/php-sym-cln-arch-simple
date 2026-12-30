<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\IntValueTrait;
use Doctrine\ORM\EntityManagerInterface;

final class DoctrineAssetImageLinkTest extends DatabaseTestCase
{
    use IntValueTrait;

    public function testListsImageIdsOrderedByPosition(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $first = $this->bed->uploadTmpImage($accountId, $user->getId());
        $second = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            imageFileIds: [$second->id, $first->id],
        );

        $link = $this->bed->get(AssetImageLinkInterface::class);

        self::assertSame([$second->id, $first->id], $link->listImageFileIds($asset->id));
        self::assertSame([], $link->listImageFileIds(UidUtils::generateString()));
    }

    public function testDeleteByAssetIdsReturningFileIdsDeletesOnlyGivenLinks(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $shared = $this->bed->uploadTmpImage($accountId, $user->getId());
        $second = $this->bed->uploadTmpImage($accountId, $user->getId());
        $foreignFile = $this->bed->uploadTmpImage($accountId, $user->getId());
        $first = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            imageFileIds: [$shared->id, $second->id],
        );
        $secondAsset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            imageFileIds: [$shared->id],
        );
        $foreign = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            imageFileIds: [$foreignFile->id],
        );

        $link = $this->bed->get(AssetImageLinkInterface::class);
        $fileIds = $this->bed->run(
            fn (): array => $link->deleteByAssetIdsReturningFileIds([$first->id, $secondAsset->id]),
        );

        sort($fileIds);
        $expected = [$shared->id, $second->id];
        sort($expected);
        self::assertSame($expected, $fileIds);
        self::assertSame([], $link->listImageFileIds($first->id));
        self::assertSame([], $link->listImageFileIds($secondAsset->id));
        self::assertSame([$foreignFile->id], $link->listImageFileIds($foreign->id));
    }

    public function testReplaceRemovesDetachedLinksUpdatesPositionsAndIsIdempotent(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $first = $this->bed->uploadTmpImage($accountId, $user->getId());
        $second = $this->bed->uploadTmpImage($accountId, $user->getId());
        $third = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            imageFileIds: [$first->id, $second->id],
        );

        $link = $this->bed->get(AssetImageLinkInterface::class);
        $removed = $this->bed->run(fn (): array => $link->replace($asset->id, [$second->id, $third->id]));

        self::assertSame([$first->id], $removed);
        self::assertSame([$second->id, $third->id], $link->listImageFileIds($asset->id));
        self::assertSame([0, 1], $this->assetFilePositions($asset->id, [$second->id, $third->id]));
        self::assertSame(2, $this->assetFileRowCount($asset->id));

        $removed = $this->bed->run(fn (): array => $link->replace($asset->id, [$second->id, $third->id]));

        self::assertSame([], $removed);
        self::assertSame([$second->id, $third->id], $link->listImageFileIds($asset->id));
        self::assertSame(2, $this->assetFileRowCount($asset->id));

        $removed = $this->bed->run(fn (): array => $link->replace($asset->id, [$third->id, $second->id]));

        self::assertSame([], $removed);
        self::assertSame([$third->id, $second->id], $link->listImageFileIds($asset->id));
        self::assertSame([0, 1], $this->assetFilePositions($asset->id, [$third->id, $second->id]));
        self::assertSame(2, $this->assetFileRowCount($asset->id));
    }

    /**
     * @param list<string> $fileIds
     *
     * @return list<int>
     */
    private function assetFilePositions(string $assetId, array $fileIds): array
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $positions = [];

        foreach ($fileIds as $fileId) {
            $position = $connection->fetchOne(
                strtr(
                    'SELECT {position} FROM {table} WHERE {file_id} = :fileId AND {asset_id} = :assetId',
                    [
                        '{position}' => AssetFileEntity::COLUMN_POSITION,
                        '{table}' => AssetFileEntity::TABLE,
                        '{file_id}' => AssetFileEntity::COLUMN_FILE_ID,
                        '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                    ],
                ),
                [
                    'fileId' => DoctrineUuidUtils::toDatabaseValue($fileId, $platform),
                    'assetId' => DoctrineUuidUtils::toDatabaseValue($assetId, $platform),
                ],
                [
                    'fileId' => DoctrineUuidUtils::bindingType(),
                    'assetId' => DoctrineUuidUtils::bindingType(),
                ],
            );
            $positions[] = self::intValue($position);
        }

        return $positions;
    }

    private function assetFileRowCount(string $assetId): int
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $count = $connection->fetchOne(
            strtr(
                'SELECT COUNT(*) FROM {table} WHERE {asset_id} = :assetId',
                [
                    '{table}' => AssetFileEntity::TABLE,
                    '{asset_id}' => AssetFileEntity::COLUMN_ASSET_ID,
                ],
            ),
            ['assetId' => DoctrineUuidUtils::toDatabaseValue($assetId, $platform)],
            ['assetId' => DoctrineUuidUtils::bindingType()],
        );

        return self::intValue($count);
    }
}
