<?php

declare(strict_types=1);

namespace App\Tests\Integration\Task;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\Read\AssetDetailModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\Task\Read\TaskLightModel;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Action\UserRegisterModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\ValueObject\Account\AccountNameVo;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use App\Tests\AuthenticatedWebTestCase;
use App\Tests\Support\TestBed;
use Symfony\Component\HttpFoundation\Response;

/** Presentation: HTTP status + error codeId. Use-case — Application Command/Query + TestBed. */
final class TaskAssetControllerTest extends AuthenticatedWebTestCase
{
    public function testListAssetsReturnsOk(): void
    {
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->client->request(
            'GET',
            '/api/tasks/'.$task->getId().'/assets',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $json = $this->decodeJsonListResponse($this->client);
        $assets = $this->decodeModelList($this->client, AssetViewModel::class);
        self::assertCount(1, $assets);
        $firstItem = $json[0] ?? null;
        self::assertIsArray($firstItem);
        self::assertArrayNotHasKey('ownerId', $firstItem);
        $owner = $assets[0]->owner;
        self::assertSame($this->demoUser->getId(), $owner->id);
        self::assertSame('Demo User', $owner->displayName);
        self::assertSame($this->demoUser->getEmail()->toString(), $owner->email);
        self::assertFalse($owner->deleted);
    }

    public function testTaskAssetsShowDeletedOwnerTombstone(): void
    {
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $activeAsset = $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Active asset');
        $deletedOwner = $this->bed->createUser(email: 'deleted@example.com', fname: 'Old', lname: 'Owner');
        $deletedOwnerAsset = $this->bed->createAssetForTask($accountId, $task->getId(), $deletedOwner->getId(), 'Deleted owner asset');
        $missingOwnerId = UidUtils::generateString();
        $missingOwnerAsset = $this->bed->createAssetForTask($accountId, $task->getId(), $missingOwnerId, 'Missing owner asset');
        $this->bed->run(fn () => $this->bed->userRepository()->delete($deletedOwner));
        $this->bed->clear();

        $this->client->request(
            'GET',
            '/api/tasks/'.$task->getId().'/assets',
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $assets = $this->decodeModelList($this->client, AssetViewModel::class);
        $assetsById = [];
        foreach ($assets as $asset) {
            $assetsById[$asset->id] = $asset;
        }

        $active = $assetsById[$activeAsset->id] ?? self::fail('Active owner asset not found.');
        self::assertSame($this->demoUser->getId(), $active->owner->id);
        self::assertFalse($active->owner->deleted);

        $expectedTombstones = [
            $deletedOwnerAsset->id => $deletedOwner->getId(),
            $missingOwnerAsset->id => $missingOwnerId,
        ];

        foreach ($expectedTombstones as $assetId => $ownerId) {
            $asset = $assetsById[$assetId] ?? self::fail(sprintf('Asset "%s" not found.', $assetId));
            self::assertSame($ownerId, $asset->owner->id);
            self::assertSame('Deleted', $asset->owner->displayName);
            self::assertNull($asset->owner->email);
            self::assertNull($asset->owner->avatar);
            self::assertTrue($asset->owner->deleted);
        }
    }

    public function testCreateAssetReturnsCreated(): void
    {
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');

        $this->requestJson(
            $this->client,
            'POST',
            '/api/tasks/'.$task->getId().'/assets',
            (new AssetCreateModel(name: 'Laptop', price: new MoneyVo(999.99), type: AssetTypeEnum::Physical))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
    }

    public function testCreateAssetForUnknownTaskReturnsNotFound(): void
    {
        $this->authenticateWithAccount();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/tasks/'.UidUtils::nil().'/assets',
            (new AssetCreateModel(name: 'Laptop', price: new MoneyVo(999.99), type: AssetTypeEnum::Physical))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateAssetWithTooManyTaskIdsReturnsUnprocessableEntity(): void
    {
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');

        $this->requestJson(
            $this->client,
            'POST',
            '/api/tasks/'.$task->getId().'/assets',
            [
                ...(new AssetCreateModel(
                    name: 'Laptop',
                    price: new MoneyVo(999.99),
                    type: AssetTypeEnum::Physical,
                ))->toArray(),
                'taskIds' => self::uniqueIds(AssetCreateModel::MAX_TASK_IDS + 1),
            ],
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testAttachAssetReturnsNoContent(): void
    {
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $otherTask = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Other task');
        $asset = $this->bed->createAssetForTask($accountId, $otherTask->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->client->request(
            'POST',
            '/api/tasks/'.$task->getId().'/assets/'.$asset->id.'/attach',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertNoContentResponse();

        $this->client->request(
            'POST',
            '/api/tasks/'.$task->getId().'/assets/'.$asset->id.'/attach',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertNoContentResponse();

        $this->client->request(
            'GET',
            '/api/assets/'.$asset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $view = $this->decodeModel($this->client, AssetDetailModel::class);
        $taskIds = array_map(static fn (TaskLightModel $task): string => $task->id, $view->tasks);
        self::assertCount(2, $taskIds);
        self::assertContains($otherTask->getId(), $taskIds);
        self::assertContains($task->getId(), $taskIds);
    }

    public function testDetachAssetReturnsNoContent(): void
    {
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->client->request(
            'DELETE',
            '/api/tasks/'.$task->getId().'/assets/'.$asset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
    }

    public function testTaskAssetsRequireAuthentication(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request('GET', '/api/tasks/'.UidUtils::nil().'/assets');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    public function testAttachAssetFromAnotherAccountReturnsNotFound(): void
    {
        $accountId = $this->authenticateWithAccount();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $foreignAsset = $this->bed->createAsset(accountId: $otherAccountId, ownerId: $this->demoUser->getId());

        $this->client->request(
            'POST',
            '/api/tasks/'.$task->getId().'/assets/'.$foreignAsset->id.'/attach',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AssetNotFound, $this->decodeErrorModel($this->client)->codeId);

        $foreignTask = $this->bed->createTask($otherAccountId, $this->demoUser->getId(), 'Foreign task');
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $this->demoUser->getId());

        $this->client->request(
            'POST',
            '/api/tasks/'.$foreignTask->getId().'/assets/'.$asset->id.'/attach',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testDetachAssetFromAnotherAccountReturnsNotFound(): void
    {
        $this->authenticateWithAccount();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $task = $this->bed->createTask($otherAccountId, $this->demoUser->getId(), 'Task');
        $foreignAsset = $this->bed->createAsset(accountId: $otherAccountId, ownerId: $this->demoUser->getId());

        $this->client->request(
            'DELETE',
            '/api/tasks/'.$task->getId().'/assets/'.$foreignAsset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AssetNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testDetachAssetWithTaskFromAnotherAccountIsNoOp(): void
    {
        $accountId = $this->authenticateWithAccount();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $task = $this->bed->createTask($accountId, $this->demoUser->getId(), 'Task');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);
        $foreignTask = $this->bed->createTask($otherAccountId, $this->demoUser->getId(), 'Foreign task');

        $this->client->request(
            'DELETE',
            '/api/tasks/'.$foreignTask->getId().'/assets/'.$asset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/api/assets/'.$asset->id, server: $this->demoAuthorizedServer());
        $detail = $this->decodeModel($this->client, AssetDetailModel::class);
        $taskIds = array_map(static fn (TaskLightModel $item): string => $item->id, $detail->tasks);
        self::assertSame([$task->getId()], $taskIds);
    }

    private function authenticateWithAccount(
        string $email = TestBed::DEMO_EMAIL,
        string $accountName = 'Account',
    ): string {
        $this->client = $this->createClientAndResetDatabase();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/auth/register',
            (new UserRegisterModel(
                email: new EmailVo($email),
                password: TestBed::DEMO_PASSWORD,
                fname: 'Demo',
                lname: 'User',
                accountName: new AccountNameVo($accountName),
            ))->toArray(),
        );
        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());

        $this->requestJson(
            $this->client,
            'POST',
            '/api/auth/login',
            (new UserLoginModel(email: new EmailVo($email), password: TestBed::DEMO_PASSWORD))->toArray(),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $login = $this->decodeModel($this->client, UserLoginSuccessModel::class);
        self::assertNotNull($login->accountId);
        $this->token = $login->token;

        $user = $this->bed->userRepository()->findByEmail(new EmailVo($email));
        self::assertNotNull($user);
        $this->demoUser = $user;

        return $login->accountId;
    }

    private function assertNoContentResponse(): void
    {
        $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
    }

    /** @return list<string> */
    private static function uniqueIds(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = UidUtils::generateString();
        }

        return $ids;
    }
}
