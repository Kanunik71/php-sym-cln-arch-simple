<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

final class DoctrineAssetImageLinkTest extends DatabaseTestCase
{
    public function testListsImageFileIdsOrderedByPosition(): void
    {
        $user = $this->bed->seedDefaultUser();
        $first = $this->bed->uploadTmpImage($user->getId());
        $second = $this->bed->uploadTmpImage($user->getId());
        $asset = $this->bed->createAsset(
            ownerId: $user->getId(),
            imageFileIds: [$second->id, $first->id],
        );

        $link = $this->bed->get(AssetImageLinkInterface::class);

        self::assertSame([$second->id, $first->id], $link->listImageFileIds($asset->id));
        self::assertSame([], $link->listImageFileIds(UidUtils::generateString()));
    }

    public function testListsImageFileIdsByAssetIdsInOneMap(): void
    {
        $user = $this->bed->seedDefaultUser();
        $first = $this->bed->uploadTmpImage($user->getId());
        $second = $this->bed->uploadTmpImage($user->getId());
        $withImages = $this->bed->createAsset(
            ownerId: $user->getId(),
            imageFileIds: [$second->id, $first->id],
        );
        $withoutImages = $this->bed->createAsset(ownerId: $user->getId());
        $missingId = UidUtils::generateString();

        $link = $this->bed->get(AssetImageLinkInterface::class);

        self::assertSame(
            [
                $withImages->id => [$second->id, $first->id],
                $withoutImages->id => [],
                $missingId => [],
            ],
            $link->listImageFileIdsByAssetIds([$withImages->id, $withoutImages->id, $missingId]),
        );
    }

    public function testDeleteByAssetIdsReturningFileIdsDeletesOnlyGivenLinks(): void
    {
        $user = $this->bed->seedDefaultUser();
        $shared = $this->bed->uploadTmpImage($user->getId());
        $second = $this->bed->uploadTmpImage($user->getId());
        $foreignFile = $this->bed->uploadTmpImage($user->getId());
        $first = $this->bed->createAsset(
            ownerId: $user->getId(),
            imageFileIds: [$shared->id, $second->id],
        );
        $secondAsset = $this->bed->createAsset(
            ownerId: $user->getId(),
            imageFileIds: [$shared->id],
        );
        $foreign = $this->bed->createAsset(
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
}
