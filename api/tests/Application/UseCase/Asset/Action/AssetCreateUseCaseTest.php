<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\UseCase\Asset\Action\AssetCreateUseCase;
use App\Application\ValueObject\Common\MoneyVo;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsAssetModelTrait;

final class AssetCreateUseCaseTest extends DatabaseTestCase
{
    use AssertsAssetModelTrait;

    public function testCreatesAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');
        $create = new AssetCreateModel(
            name: 'Laptop',
            price: new MoneyVo(999.99),
            type: AssetTypeEnum::Physical,
        );

        $createAsset = $this->bed->get(AssetCreateUseCase::class);

        $result = $createAsset->execute(
            $create,
            userId: $user->getId(),
            taskId: $task->getId(),
        );

        $this->assertSame($create->name, $result->name);
        $this->assertSame($create->price->toFloat(), $result->price);
        $this->assertSame(AssetTypeEnum::Physical, $result->type);
        $this->assertSame([$task->getId()], $result->taskIds);
        $this->assertTrue($result->inProgress);

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($result->id);
        $this->assertNotNull($persisted);
        $this->assertAssetModelMatches($persisted, $result, [$task->getId()]);
    }

    public function testCreatesStandaloneAssetWithTaskIds(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');

        $createAsset = $this->bed->get(AssetCreateUseCase::class);

        $result = $createAsset->execute(
            new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                taskIds: [$task->getId()],
            ),
            userId: $user->getId(),
        );

        $this->assertSame([$task->getId()], $result->taskIds);
    }

    public function testRollsBackAssetWhenFileAttachFails(): void
    {
        $user = $this->bed->seedDefaultUser();
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $foreignFile = $this->bed->uploadTmpImage($otherUser->getId());

        $createAsset = $this->bed->get(AssetCreateUseCase::class);

        try {
            $createAsset->execute(
                new AssetCreateModel(
                    name: 'Laptop',
                    price: new MoneyVo(999.99),
                    type: AssetTypeEnum::Physical,
                    imageFileIds: [$foreignFile->id],
                ),
                userId: $user->getId(),
            );
            self::fail('Attach of a foreign file must fail.');
        } catch (UnauthorizedFileAccessException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }

        $assets = $this->bed->assetRepository();
        $persisted = $assets->listByOwnerId($user->getId());
        $this->assertCount(0, $persisted);
    }
}
