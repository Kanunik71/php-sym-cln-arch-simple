<?php

declare(strict_types=1);

namespace App\Tests\Integration\Asset;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\Read\AssetDetailModel;
use App\Application\Model\Asset\Read\AssetPageModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use App\Tests\AuthenticatedWebTestCase;
use Symfony\Component\HttpFoundation\Response;

/** Presentation: HTTP status + error codeId. Use-case — Application Command/Query + TestBed. */
final class AssetControllerTest extends AuthenticatedWebTestCase
{
    public function testListAssetsReturnsOk(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createActiveTask($this->demoUser->getId(), 'Build feature');
        $this->bed->createAssetForTask($task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->client->request(
            'GET',
            '/api/assets',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $page = $this->decodeModel($this->client, AssetPageModel::class);
        $this->assertSame(1, $page->page);
        $this->assertSame(20, $page->perPage);
        $this->assertSame(1, $page->total);
    }

    public function testListRejectsInvalidPerPage(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request('GET', '/api/assets?perPage=0', server: $this->demoAuthorizedServer());

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testGetAssetReturnsOk(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createActiveTask($this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->client->request(
            'GET',
            '/api/assets/'.$asset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testGetUnknownAssetReturnsNotFound(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'GET',
            '/api/assets/'.UidUtils::nil(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AssetNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testAssetsRequireAuthentication(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request('GET', '/api/assets');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    public function testCreateAssetReturnsCreated(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createActiveTask($this->demoUser->getId(), 'Build feature');

        $this->requestJson(
            $this->client,
            'POST',
            '/api/assets',
            (new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                taskIds: [$task->getId()],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
    }

    public function testUpdateAssetReturnsOk(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createActiveTask($this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/assets/'.$asset->id,
            (new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99)))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testCreateAssetWithUnknownTaskReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/assets',
            (new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                taskIds: [UidUtils::nil()],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateAssetWithUnknownImageFileReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/assets',
            (new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                imageFileIds: [UidUtils::nil()],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::FileNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testUpdateUnknownAssetReturnsNotFound(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/assets/'.UidUtils::nil(),
            (new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99)))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AssetNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testUpdateAssetWithUnknownImageFileReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createActiveTask($this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/assets/'.$asset->id,
            (new AssetUpdateModel(
                name: 'Desktop',
                price: new MoneyVo(1299.99),
                imageFileIds: [UidUtils::nil()],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::FileNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateAssetWithForeignImageFileReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();
        $otherUser = $this->createUser(email: 'other@example.com');
        $foreignFile = $this->bed->uploadTmpImage($otherUser->getId());

        $this->requestJson(
            $this->client,
            'POST',
            '/api/assets',
            (new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$foreignFile->id],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UnauthorizedFileAccess, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testUpdateAssetWithForeignImageFileReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createActiveTask($this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);
        $otherUser = $this->createUser(email: 'other@example.com');
        $foreignFile = $this->bed->uploadTmpImage($otherUser->getId());

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/assets/'.$asset->id,
            (new AssetUpdateModel(
                name: 'Desktop',
                price: new MoneyVo(1299.99),
                imageFileIds: [$foreignFile->id],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UnauthorizedFileAccess, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateAssetWithForeignTaskReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();
        $otherUser = $this->createUser(email: 'other@example.com');
        $foreignTask = $this->bed->createTask(
            ownerId: $otherUser->getId(),
            name: 'Foreign task',
            users: [TaskUserModel::create($otherUser->getId(), TaskUserStatusEnum::Active)],
        );

        $this->requestJson(
            $this->client,
            'POST',
            '/api/assets',
            (new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                taskIds: [$foreignTask->getId()],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UnauthorizedTaskAccess, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testDeleteAssetReturnsNoContent(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createActiveTask($this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->client->request(
            'DELETE',
            '/api/assets/'.$asset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
    }

    public function testCreateAssetWithTooManyTaskIdsReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/assets',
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

    public function testCreateAssetWithTooManyImageFileIdsReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/assets',
            [
                ...(new AssetCreateModel(
                    name: 'Laptop',
                    price: new MoneyVo(999.99),
                    type: AssetTypeEnum::Physical,
                ))->toArray(),
                'imageFileIds' => self::uniqueIds(AssetCreateModel::MAX_IMAGE_FILE_IDS + 1),
            ],
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateAssetWithDuplicateImageFileIdsWithinLimitReturnsCreated(): void
    {
        $this->createAuthenticatedClient();
        $file = $this->bed->uploadTmpImage($this->demoUser->getId());

        $this->requestJson(
            $this->client,
            'POST',
            '/api/assets',
            [
                ...(new AssetCreateModel(
                    name: 'Laptop',
                    price: new MoneyVo(999.99),
                    type: AssetTypeEnum::Physical,
                ))->toArray(),
                'imageFileIds' => array_fill(0, AssetCreateModel::MAX_IMAGE_FILE_IDS + 1, $file->id),
            ],
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        $created = $this->decodeModel($this->client, AssetViewModel::class);

        $this->client->request('GET', '/api/assets/'.$created->id, server: $this->demoAuthorizedServer());

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $detail = $this->decodeModel($this->client, AssetDetailModel::class);
        self::assertCount(1, $detail->images);
    }

    public function testUpdateAssetWithTooManyImageFileIdsReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createActiveTask($this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/assets/'.$asset->id,
            [
                ...(new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99)))->toArray(),
                'imageFileIds' => self::uniqueIds(AssetUpdateModel::MAX_IMAGE_FILE_IDS + 1),
            ],
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);

        $this->client->request('GET', '/api/assets/'.$asset->id, server: $this->demoAuthorizedServer());
        $detail = $this->decodeModel($this->client, AssetDetailModel::class);
        self::assertSame([], $detail->images);
    }

    public function testUpdateAssetWithDuplicateImageFileIdsWithinLimitReturnsOk(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createActiveTask($this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);
        $file = $this->bed->uploadTmpImage($this->demoUser->getId());

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/assets/'.$asset->id,
            [
                ...(new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99)))->toArray(),
                'imageFileIds' => array_fill(0, AssetUpdateModel::MAX_IMAGE_FILE_IDS + 1, $file->id),
            ],
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/api/assets/'.$asset->id, server: $this->demoAuthorizedServer());
        $detail = $this->decodeModel($this->client, AssetDetailModel::class);
        self::assertCount(1, $detail->images);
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
