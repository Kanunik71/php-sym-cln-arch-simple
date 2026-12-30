<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Query;

use App\Application\Model\Common\PaginationModel;
use App\Application\UseCase\Asset\Query\AssetListQueryUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsAssetModelTrait;
use DateTimeImmutable;

final class AssetListQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsAssetModelTrait;

    public function testReturnsAssetsForUser(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $user->getId(), 'Laptop', 999.99);

        $this->bed->clear();

        $listAssets = $this->bed->get(AssetListQueryUseCase::class);

        $page = $listAssets->execute(
            userId: $user->getId(),
            accountId: $accountId,
            pagination: new PaginationModel(page: 1, perPage: 20),
        );

        $this->assertSame(1, $page->total);
        $this->assertSame(1, $page->page);
        $this->assertSame(20, $page->perPage);
        $this->assertCount(1, $page->items);
        $this->assertSame($asset->id, $page->items[0]->id);
        $this->assertAssetModelMatches($asset, $page->items[0], [$task->getId()]);
    }

    public function testPaginatesByCreatedAtThenId(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $other = $this->bed->createUser();
        $this->bed->addAccountMember($accountId, $other->getId());
        $older = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Older',
            createdAt: new DateTimeImmutable('2026-01-01 00:00:00'),
        );
        $newer = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Newer',
            createdAt: new DateTimeImmutable('2026-02-01 00:00:00'),
        );
        $this->bed->createAsset(accountId: $accountId, ownerId: $other->getId(), name: 'Other user');
        $this->bed->createAsset(accountId: $otherAccountId, ownerId: $user->getId(), name: 'Other account');

        $listAssets = $this->bed->get(AssetListQueryUseCase::class);

        $first = $listAssets->execute(
            userId: $user->getId(),
            accountId: $accountId,
            pagination: new PaginationModel(page: 1, perPage: 1),
        );
        $second = $listAssets->execute(
            userId: $user->getId(),
            accountId: $accountId,
            pagination: new PaginationModel(page: 2, perPage: 1),
        );

        $this->assertSame(2, $first->total);
        $this->assertSame([$newer->id], array_map(static fn ($item) => $item->id, $first->items));
        $this->assertSame([$older->id], array_map(static fn ($item) => $item->id, $second->items));
    }
}
