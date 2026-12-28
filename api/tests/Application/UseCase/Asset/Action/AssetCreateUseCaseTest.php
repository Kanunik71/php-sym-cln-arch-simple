<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Exception\Task\TaskNotFoundException;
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
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $create = new AssetCreateModel(
            name: 'Laptop',
            price: new MoneyVo(999.99),
            type: AssetTypeEnum::Physical,
        );

        $createAsset = $this->bed->get(AssetCreateUseCase::class);

        $result = $createAsset->execute(
            $create,
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
        );

        $this->assertSame($create->name, $result->name);
        $this->assertSame($create->price->toFloat(), $result->price);
        $this->assertSame(AssetTypeEnum::Physical, $result->type);
        $this->assertSame([$task->getId()], $result->taskIds);
        $this->assertTrue($result->inProgress);

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($result->id, $accountId);
        $this->assertNotNull($persisted);
        $this->assertSame($accountId, $persisted->accountId);
        $this->assertAssetModelMatches($persisted, $result, [$task->getId()]);
    }

    public function testCreatesStandaloneAssetWithTaskIds(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');

        $createAsset = $this->bed->get(AssetCreateUseCase::class);

        $result = $createAsset->execute(
            new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                taskIds: [$task->getId()],
            ),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertSame([$task->getId()], $result->taskIds);
    }

    public function testRollsBackAssetWhenFileAttachFails(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $foreignFile = $this->bed->uploadTmpImage($accountId, $otherUser->getId());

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
                accountId: $accountId,
            );
            self::fail('Attach of a foreign file must fail.');
        } catch (UnauthorizedFileAccessException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }

        $assets = $this->bed->assetRepository();
        $persisted = $assets->listByOwnerId($accountId, $user->getId());
        $this->assertCount(0, $persisted);
    }

    public function testRejectsFileFromAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $foreignFile = $this->bed->uploadTmpImage($otherAccountId, $user->getId());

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
                accountId: $accountId,
            );
            self::fail('File from another account must be rejected.');
        } catch (FileNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }

        self::assertCount(0, $this->bed->assetRepository()->listByOwnerId($accountId, $user->getId()));
    }

    public function testRejectsGlobalAvatarFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $globalFile = $this->bed->uploadGlobalTmpImage($user->getId());

        $createAsset = $this->bed->get(AssetCreateUseCase::class);

        $this->expectException(FileNotFoundException::class);

        $createAsset->execute(
            new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$globalFile->id],
            ),
            userId: $user->getId(),
            accountId: $accountId,
        );
    }

    public function testRejectsTaskFromAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $foreignTask = $this->bed->createTask($otherAccountId, $user->getId(), 'Foreign task');

        $createAsset = $this->bed->get(AssetCreateUseCase::class);

        try {
            $createAsset->execute(
                new AssetCreateModel(
                    name: 'Laptop',
                    price: new MoneyVo(999.99),
                    type: AssetTypeEnum::Physical,
                    taskIds: [$foreignTask->getId()],
                ),
                userId: $user->getId(),
                accountId: $accountId,
            );
            self::fail('Task from another account must be rejected.');
        } catch (TaskNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }
    }
}
