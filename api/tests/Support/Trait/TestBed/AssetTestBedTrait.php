<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\TestBed;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Model\Asset\AssetModel;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use LogicException;

trait AssetTestBedTrait
{
    public function assetRepository(): AssetRepositoryInterface
    {
        return $this->assets;
    }

    /**
     * Persist any structurally valid AssetModel row (+ optional junction links).
     *
     * @param list<string> $taskIds
     * @param list<string> $imageFileIds
     */
    public function createAsset(
        string $ownerId,
        string $name = 'Asset',
        array $taskIds = [],
        float $price = 100.0,
        AssetTypeEnum $type = AssetTypeEnum::Physical,
        ?string $id = null,
        ?DateTimeImmutable $createdAt = null,
        array $imageFileIds = [],
    ): AssetModel {
        $now = $createdAt ?? new DateTimeImmutable();
        $saved = $this->run(fn (): AssetModel => $this->assets->save(
            new AssetModel(
                id: $id ?? UidUtils::generateString(),
                name: $name,
                price: new MoneyVo($price),
                type: $type,
                ownerId: $ownerId,
                createdAt: $now,
                updatedAt: $now,
            ),
            imageFileIds: $imageFileIds,
        ));

        if ($taskIds !== []) {
            $this->run(function () use ($saved, $taskIds): void {
                $this->assetTaskLink()->replace($saved->id, $taskIds);
            });
        }

        return $saved;
    }

    public function createAssetForTask(
        string $taskId,
        string $ownerId,
        string $name = 'Asset',
        float $price = 100.0,
        AssetTypeEnum $type = AssetTypeEnum::Physical,
    ): AssetModel {
        return $this->createAsset(
            ownerId: $ownerId,
            name: $name,
            taskIds: [$taskId],
            price: $price,
            type: $type,
        );
    }

    public function linkAssetToTask(AssetModel $asset, string $taskId): AssetModel
    {
        $this->run(function () use ($asset, $taskId): void {
            $this->assetTaskLink()->attach($asset->id, $taskId);
        });

        return $this->assets->findById($asset->id) ?? throw new LogicException(sprintf('Asset "%s" not found.', $asset->id));
    }

    public function findAssetById(string $id): ?AssetModel
    {
        return $this->assets->findById($id);
    }
}
