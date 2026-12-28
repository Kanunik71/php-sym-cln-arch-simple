<?php

declare(strict_types=1);

namespace App\Tests\Integration\File;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\File\FileStatusEnum;
use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\File\FileModel;
use App\Application\Model\File\Read\FileUploadTicketModel;
use App\Application\Model\File\Read\FileViewModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Action\UserRegisterModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Model\User\UserModel;
use App\Application\Port\File\FileDownloadUrlProviderInterface;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\PasswordHasherInterface;
use App\Application\ValueObject\Account\AccountNameVo;
use App\Application\ValueObject\Common\EmailVo;
use App\Infrastructure\Persistence\Doctrine\Entity\AccountEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\UidUtils;
use App\Tests\AuthenticatedWebTestCase;
use App\Tests\Support\TestBed;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;

final class FileControllerTest extends AuthenticatedWebTestCase
{
    public function testPresignedUploadFlow(): void
    {
        $accountId = $this->authenticateWithAccount();
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->initUpload(
            originalName: 'photo.jpg',
            sizeBytes: strlen($bytes),
            mimeType: 'image/jpeg',
        );

        self::assertSame('tmp/'.$ticket->uploadId, $ticket->key);
        self::assertSame('PUT', $ticket->method);
        self::assertSame(['Content-Type' => 'image/jpeg'], $ticket->headers);

        $parts = parse_url($ticket->url);
        self::assertIsArray($parts);
        self::assertIsString($parts['path'] ?? null);
        $uploadPath = $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');

        $this->client->request(
            'PUT',
            $uploadPath,
            server: ['CONTENT_TYPE' => 'image/jpeg'],
            content: $bytes,
        );
        $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());

        $this->client->request(
            'POST',
            '/api/files/uploads/'.$ticket->uploadId.'/complete',
            server: $this->demoAuthorizedServer(),
        );
        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());

        $file = $this->decodeModel($this->client, FileViewModel::class);
        self::assertSame($ticket->uploadId, $file->id);
        self::assertSame(FileStatusEnum::Temporary, $file->status);
        self::assertSame('photo.jpg', $file->originalName);
        self::assertSame('image/jpeg', $file->mimeType);
        self::assertSame(strlen($bytes), $file->sizeBytes);

        $persisted = $this->bed->findFileById($ticket->uploadId);
        self::assertNotNull($persisted);
        self::assertSame($accountId, $persisted->accountId);

        $storage = $this->bed->get(FileStorageInterface::class);
        self::assertFalse($storage->exists($ticket->key));
        self::assertTrue($storage->exists(FileModel::storageKey($ticket->uploadId)));
    }

    public function testLocalUploadRejectsInvalidSignature(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request(
            'PUT',
            '/api/files/uploads/'.UidUtils::nil(),
            server: ['CONTENT_TYPE' => 'image/jpeg'],
            content: 'bytes',
        );

        $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UnauthorizedFileAccess, $this->decodeErrorModel($client)->codeId);
    }

    public function testCompleteRejectsMimeMismatch(): void
    {
        $this->authenticateWithAccount();
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->initUpload(
            originalName: 'photo.png',
            sizeBytes: strlen($bytes),
            mimeType: 'image/png',
        );
        $parts = parse_url($ticket->url);
        self::assertIsArray($parts);
        self::assertIsString($parts['path'] ?? null);
        $uploadPath = $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');

        $this->client->request(
            'PUT',
            $uploadPath,
            server: ['CONTENT_TYPE' => 'image/png'],
            content: $bytes,
        );
        $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());

        $this->client->request(
            'POST',
            '/api/files/uploads/'.$ticket->uploadId.'/complete',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCompleteUploadFromAnotherAccountReturnsNotFound(): void
    {
        $accountId = $this->authenticateWithAccount();
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->initUpload(
            originalName: 'photo.jpg',
            sizeBytes: strlen($bytes),
            mimeType: 'image/jpeg',
        );
        $parts = parse_url($ticket->url);
        self::assertIsArray($parts);
        self::assertIsString($parts['path'] ?? null);
        $uploadPath = $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');

        $this->client->request(
            'PUT',
            $uploadPath,
            server: ['CONTENT_TYPE' => 'image/jpeg'],
            content: $bytes,
        );
        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());

        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        self::assertNotSame($accountId, $otherAccountId);
        $this->bed->run(fn () => $this->bed->userRepository()->updateLastAccountId(
            $this->demoUser->getId(),
            $otherAccountId,
        ));
        $otherToken = $this->loginAs($this->demoUser->getEmail()->toString());

        $this->client->request(
            'POST',
            '/api/files/uploads/'.$ticket->uploadId.'/complete',
            server: $this->authorizedServer($otherToken),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::FileNotFound, $this->decodeErrorModel($this->client)->codeId);
        self::assertNull($this->bed->findFileById($ticket->uploadId));
    }

    public function testUploadRequiresAccountContext(): void
    {
        $this->client = $this->createClientAndResetDatabase();
        $email = 'accountless@example.com';
        $this->requestJson(
            $this->client,
            'POST',
            '/api/auth/register',
            (new UserRegisterModel(
                email: new EmailVo($email),
                password: TestBed::DEMO_PASSWORD,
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
        self::assertNull($login->accountId);

        $this->requestJson(
            $this->client,
            'POST',
            '/api/files/uploads',
            [
                'originalName' => 'photo.jpg',
                'sizeBytes' => strlen(TestBed::minimalJpeg()),
                'mimeType' => 'image/jpeg',
            ],
            server: $this->authorizedServer($login->token),
        );

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testSignedDownloadUrlWorksWithoutJwt(): void
    {
        $accountId = $this->authenticateWithAccount(email: 'owner@example.com');
        $other = $this->createMemberUser($accountId, 'other@example.com');
        $file = $this->bed->uploadTmpImage($accountId, $this->demoUser->getId());
        $task = $this->bed->createTask(
            $accountId,
            $this->demoUser->getId(),
            'Shared',
            status: TaskStatusEnum::Active,
            estimateTime: 60,
            users: [
                TaskUserModel::create($this->demoUser->getId(), TaskUserStatusEnum::Active),
                TaskUserModel::create($other->getId(), TaskUserStatusEnum::Active),
            ],
        );
        $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $this->demoUser->getId(),
            name: 'Shot',
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );

        $otherToken = $this->loginAs('other@example.com');
        $this->client->request(
            'GET',
            '/api/tasks/'.$task->getId().'/assets',
            server: $this->authorizedServer($otherToken),
        );
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $assets = $this->decodeModelList($this->client, AssetViewModel::class);
        self::assertNotEmpty($assets);
        $url = $assets[0]->mainImage?->url;
        self::assertNotNull($url);
        $signedUrl = $this->relativePath($url);

        $this->client->request('GET', $signedUrl);

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->assertStringStartsWith('image/jpeg', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $this->assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('inline;', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        $this->client->request('GET', '/api/files/'.$file->id.'/download');

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UnauthorizedFileAccess, $this->decodeErrorModel($this->client)->codeId);

        $this->bed->get(FileStorageInterface::class)->delete(FileModel::storageKey($file->id));
        $this->client->request('GET', $signedUrl);

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::FileNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testDownloadOfDeletedFileReturnsNotFound(): void
    {
        $accountId = $this->authenticateWithAccount();
        $file = $this->bed->uploadTmpImage($accountId, $this->demoUser->getId());
        $signedUrl = $this->signedDownloadPath($file->id);

        $this->bed->run(fn () => $this->bed->fileRepository()->delete($file));

        $this->client->request('GET', $signedUrl);

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::FileNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testDownloadOfFileFromSoftDeletedAccountRemainsAvailableUntilRetention(): void
    {
        $accountId = $this->authenticateWithAccount();
        $file = $this->bed->uploadTmpImage($accountId, $this->demoUser->getId());
        $signedUrl = $this->signedDownloadPath($file->id);

        $this->client->request(
            'DELETE',
            '/api/accounts/'.$accountId,
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', $signedUrl);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $connection->executeStatement(
            strtr('UPDATE {table} SET {deleted_at} = :deletedAt WHERE {id} = :id', [
                '{table}' => AccountEntity::TABLE,
                '{deleted_at}' => AccountEntity::COLUMN_DELETED_AT,
                '{id}' => AccountEntity::COLUMN_ID,
            ]),
            [
                'deletedAt' => new DateTimeImmutable('-40 days'),
                'id' => DoctrineUuidUtils::toDatabaseValue($accountId, $platform),
            ],
            [
                'deletedAt' => Types::DATETIME_IMMUTABLE,
                'id' => DoctrineUuidUtils::bindingType(),
            ],
        );
        $this->runCleanupDeletedCommand();

        $this->client->request('GET', $signedUrl);
        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::FileNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    private function runCleanupDeletedCommand(): void
    {
        $application = new Application($this->client->getKernel());
        $application->setAutoExit(false);
        $tester = new CommandTester($application->find('app:data:cleanup-deleted'));

        self::assertSame(0, $tester->execute([]));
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

    private function createMemberUser(string $accountId, string $email): UserModel
    {
        $now = new DateTimeImmutable();
        $user = new UserModel(
            id: UidUtils::generateString(),
            fname: 'Other',
            lname: 'User',
            email: new EmailVo($email),
            passwordHash: $this->bed->get(PasswordHasherInterface::class)->hash(TestBed::DEMO_PASSWORD),
            createdAt: $now,
            updatedAt: $now,
        );
        $saved = $this->bed->run(fn () => $this->bed->userRepository()->save($user));
        $accounts = $this->bed->accountRepository();
        $this->bed->run(fn () => $accounts->addMember(
            AccountMemberModel::create($accountId, $saved->getId(), AccountRoleEnum::Member),
        ));
        $this->bed->run(fn () => $this->bed->userRepository()->updateLastAccountId(
            $saved->getId(),
            $accountId,
        ));

        return $saved;
    }

    private function initUpload(
        string $originalName,
        int $sizeBytes,
        string $mimeType,
    ): FileUploadTicketModel {
        $this->requestJson(
            $this->client,
            'POST',
            '/api/files/uploads',
            [
                'originalName' => $originalName,
                'sizeBytes' => $sizeBytes,
                'mimeType' => $mimeType,
            ],
            server: $this->demoAuthorizedServer(),
        );
        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());

        $ticket = $this->decodeModel($this->client, FileUploadTicketModel::class);
        self::assertInstanceOf(FileUploadTicketModel::class, $ticket);

        return $ticket;
    }

    private function signedDownloadPath(string $fileId): string
    {
        $url = $this->bed->get(FileDownloadUrlProviderInterface::class)->buildDownloadUrl($fileId);

        return $this->relativePath($url);
    }

    private function relativePath(string $url): string
    {
        $parts = parse_url($url);
        self::assertIsArray($parts);
        self::assertIsString($parts['path'] ?? null);

        return $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
