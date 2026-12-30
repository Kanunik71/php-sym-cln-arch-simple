<?php

declare(strict_types=1);

namespace App\Tests\Integration\Asset;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\Read\AssetDetailModel;
use App\Application\Model\Asset\Read\AssetPageModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Action\UserRegisterModel;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Model\User\UserModel;
use App\Application\ValueObject\Account\AccountNameVo;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\MoneyVo;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Shared\Utils\UidUtils;
use App\Tests\AuthenticatedWebTestCase;
use App\Tests\Support\TestBed;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\Response;

/** Presentation: HTTP status + error codeId. Use-case — Application Command/Query + TestBed. */
final class AssetControllerTest extends AuthenticatedWebTestCase
{
    public function testListAssetsReturnsOk(): void
    {
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->client->request(
            'GET',
            '/api/assets',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $json = $this->decodeJsonResponse($this->client);
        $page = AssetPageModel::fromArray($json);
        $this->assertSame(1, $page->page);
        $this->assertSame(20, $page->perPage);
        $this->assertSame(1, $page->total);
        $items = $json['items'] ?? null;
        self::assertIsArray($items);
        $firstItem = $items[0] ?? null;
        self::assertIsArray($firstItem);
        self::assertArrayNotHasKey('ownerId', $firstItem);
        $owner = $page->items[0]->owner;
        self::assertSame($this->demoUser->getId(), $owner->id);
        self::assertSame('Demo User', $owner->displayName);
        self::assertSame($this->demoUser->getEmail()->toString(), $owner->email);
        self::assertNull($owner->avatar);
        self::assertFalse($owner->deleted);
    }

    public function testListRejectsInvalidPerPage(): void
    {
        $this->authenticateWithAccount();

        $this->client->request('GET', '/api/assets?perPage=0', server: $this->demoAuthorizedServer());

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testGetAssetReturnsOk(): void
    {
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->client->request(
            'GET',
            '/api/assets/'.$asset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $json = $this->decodeJsonResponse($this->client);
        $detail = AssetDetailModel::fromArray($json);
        self::assertArrayNotHasKey('ownerId', $json);
        $owner = $detail->owner;
        self::assertSame($this->demoUser->getId(), $owner->id);
        self::assertSame('Demo User', $owner->displayName);
        self::assertSame($this->demoUser->getEmail()->toString(), $owner->email);
        self::assertNull($owner->avatar);
        self::assertFalse($owner->deleted);
    }

    public function testGetAssetOwnerCardUsesEmailFallbackAndAvatar(): void
    {
        $accountId = $this->authenticateWithAccount();
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $this->demoUser->getId(), name: 'Laptop');
        $file = $this->bed->uploadTmpImage($accountId, $this->demoUser->getId());

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(fname: null, lname: null, avatarFileId: $file->id))->toArray(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/api/assets/'.$asset->id, server: $this->demoAuthorizedServer());

        $status = $this->client->getResponse()->getStatusCode();
        self::assertSame(Response::HTTP_OK, $status);
        $detail = $this->decodeModel($this->client, AssetDetailModel::class);
        $owner = $detail->owner;
        $email = $this->demoUser->getEmail()->toString();
        self::assertSame($this->demoUser->getId(), $owner->id);
        self::assertSame($email, $owner->displayName);
        self::assertSame($email, $owner->email);
        self::assertFalse($owner->deleted);
        self::assertNotNull($owner->avatar);
        self::assertSame($file->id, $owner->avatar->id);
        self::assertStringContainsString($file->id, $owner->avatar->url);
    }

    public function testGetAssetWithMissingImageFileReturnsOkAndDownloadNotFound(): void
    {
        $accountId = $this->authenticateWithAccount();
        $file = $this->bed->uploadTmpImage($accountId, $this->demoUser->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $this->demoUser->getId(),
            name: 'Laptop',
            imageFileIds: [$file->id],
        );
        $this->bed->run(fn () => $this->bed->fileRepository()->delete($file));
        $this->bed->clear();

        $this->client->request(
            'GET',
            '/api/assets/'.$asset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $detail = $this->decodeModel($this->client, AssetDetailModel::class);
        self::assertCount(1, $detail->images);
        self::assertSame($file->id, $detail->images[0]->id);

        $this->client->request('GET', $this->relativePath($detail->images[0]->url));

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::FileNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testGetUnknownAssetReturnsNotFound(): void
    {
        $this->authenticateWithAccount();

        $this->client->request(
            'GET',
            '/api/assets/'.UidUtils::nil(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AssetNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testGetAssetFromAnotherAccountReturnsNotFound(): void
    {
        $accountId = $this->authenticateWithAccount();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $asset = $this->bed->createAsset(accountId: $otherAccountId, ownerId: $this->demoUser->getId(), name: 'Foreign');
        self::assertNotSame($accountId, $otherAccountId);

        $this->client->request(
            'GET',
            '/api/assets/'.$asset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AssetNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testListReturnsOnlyCurrentAccountAssets(): void
    {
        $accountId = $this->authenticateWithAccount();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $this->bed->createAsset(accountId: $accountId, ownerId: $this->demoUser->getId(), name: 'Current');
        $this->bed->createAsset(accountId: $otherAccountId, ownerId: $this->demoUser->getId(), name: 'Foreign');

        $this->client->request('GET', '/api/assets', server: $this->demoAuthorizedServer());

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $page = $this->decodeModel($this->client, AssetPageModel::class);
        $this->assertSame(1, $page->total);
        $this->assertSame('Current', $page->items[0]->name);
    }

    public function testAssetsRequireAuthentication(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request('GET', '/api/assets');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    public function testCreateAssetReturnsCreated(): void
    {
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');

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
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/assets/'.$asset->id,
            (new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99)))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testUpdateAssetOnVersionConflictReturnsConflict(): void
    {
        $accountId = $this->authenticateWithAccount();
        $this->client->disableReboot();
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $this->demoUser->getId(), name: 'Laptop');
        $entityManager = $this->bed->get(EntityManagerInterface::class);
        $externalConnection = DriverManager::getConnection($entityManager->getConnection()->getParams());
        $attempts = 0;
        $listener = function (OnFlushEventArgs $args) use (&$attempts, $externalConnection, $asset): void {
            ++$attempts;
            $externalConnection->beginTransaction();
            $externalConnection->executeStatement(strtr(
                'UPDATE {table} SET {version} = {version} + 1 WHERE {id} = CAST(:id AS UUID)',
                [
                    '{table}' => AssetEntity::TABLE,
                    '{version}' => AssetEntity::COLUMN_VERSION,
                    '{id}' => AssetEntity::COLUMN_ID,
                ],
            ), ['id' => $asset->id]);
            $externalConnection->commit();
        };
        $entityManager->getEventManager()->addEventListener(Events::onFlush, $listener);

        try {
            $this->requestJson(
                $this->client,
                'PUT',
                '/api/assets/'.$asset->id,
                (new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99)))->toArray(),
                server: $this->demoAuthorizedServer(),
            );
        } finally {
            $entityManager->getEventManager()->removeEventListener(Events::onFlush, $listener);
        }

        $this->assertSame(4, $attempts);
        $this->assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AssetUpdateConflict, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateAssetWithUnknownTaskReturnsUnprocessableEntity(): void
    {
        $this->authenticateWithAccount();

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

    public function testCreateAssetWithTaskFromAnotherAccountReturnsUnprocessableEntity(): void
    {
        $this->authenticateWithAccount();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $foreignTask = $this->bed->createTask($otherAccountId, $this->demoUser->getId(), 'Foreign task');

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
        $this->assertSame(ErrorCodeEnum::TaskNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateAssetWithUnknownImageFileReturnsUnprocessableEntity(): void
    {
        $this->authenticateWithAccount();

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

    public function testCreateAssetWithOwnFileFromAnotherAccountReturnsCreated(): void
    {
        $this->authenticateWithAccount();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other');
        $file = $this->bed->uploadTmpImage($otherAccountId, $this->demoUser->getId());

        $this->requestJson(
            $this->client,
            'POST',
            '/api/assets',
            (new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$file->id],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
    }

    public function testUpdateUnknownAssetReturnsNotFound(): void
    {
        $this->authenticateWithAccount();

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
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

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
        $accountId = $this->authenticateWithAccount();
        $otherUser = $this->createMemberUser($accountId, 'other@example.com');
        $foreignFile = $this->bed->uploadTmpImage($accountId, $otherUser->getId());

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
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);
        $otherUser = $this->createMemberUser($accountId, 'other@example.com');
        $foreignFile = $this->bed->uploadTmpImage($accountId, $otherUser->getId());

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

    public function testUpdateAssetWithOwnFileFromAnotherAccountReturnsOk(): void
    {
        $accountId = $this->authenticateWithAccount();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $this->demoUser->getId(), name: 'Laptop');
        $file = $this->bed->uploadTmpImage($otherAccountId, $this->demoUser->getId());

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/assets/'.$asset->id,
            (new AssetUpdateModel(
                name: 'Desktop',
                price: new MoneyVo(1299.99),
                imageFileIds: [$file->id],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testCreateAssetWithForeignTaskReturnsUnprocessableEntity(): void
    {
        $accountId = $this->authenticateWithAccount();
        $otherUser = $this->createMemberUser($accountId, 'other@example.com');
        $foreignTask = $this->bed->createTask(
            $accountId,
            $otherUser->getId(),
            'Foreign task',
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
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

        $this->client->request(
            'DELETE',
            '/api/assets/'.$asset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());

        $this->client->request(
            'GET',
            '/api/assets/'.$asset->id,
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AssetNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateAssetWithTooManyTaskIdsReturnsUnprocessableEntity(): void
    {
        $this->authenticateWithAccount();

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
        $this->authenticateWithAccount();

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
        $accountId = $this->authenticateWithAccount();
        $file = $this->bed->uploadTmpImage($accountId, $this->demoUser->getId());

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
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);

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
        $accountId = $this->authenticateWithAccount();
        $task = $this->bed->createActiveTask($accountId, $this->demoUser->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $this->demoUser->getId(), 'Laptop', 999.99);
        $file = $this->bed->uploadTmpImage($accountId, $this->demoUser->getId());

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
            (new UserLoginModel(
                email: new EmailVo($email),
                password: TestBed::DEMO_PASSWORD,
            ))->toArray(),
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

    private function createMemberUser(string $accountId, string $email): UserModel
    {
        $now = new DateTimeImmutable();
        $user = new UserModel(
            id: UidUtils::generateString(),
            fname: 'Other',
            lname: 'User',
            email: new EmailVo($email),
            passwordHash: 'hash',
            createdAt: $now,
            updatedAt: $now,
        );
        $saved = $this->bed->run(fn () => $this->bed->userRepository()->save($user));
        $accounts = $this->bed->accountRepository();
        $this->bed->run(fn () => $accounts->addMember(
            AccountMemberModel::create($accountId, $saved->getId(), AccountRoleEnum::Member),
        ));

        return $saved;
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
