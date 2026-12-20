<?php

declare(strict_types=1);

namespace App\Tests\Integration\File;

use App\Application\Enum\File\FileStatusEnum;
use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\File\FileModel;
use App\Application\Model\File\Read\FileUploadTicketModel;
use App\Application\Model\File\Read\FileViewModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Port\File\FileStorageInterface;
use App\Shared\Utils\UidUtils;
use App\Tests\AuthenticatedWebTestCase;
use App\Tests\Support\TestBed;
use Symfony\Component\HttpFoundation\Response;

final class FileControllerTest extends AuthenticatedWebTestCase
{
    public function testFilesRequireAuthentication(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request('GET', '/api/files/00000000-0000-4000-8000-000000000001');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    public function testPresignedUploadFlow(): void
    {
        $this->createAuthenticatedClient();
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->initUpload(
            originalName: 'photo.jpg',
            sizeBytes: strlen($bytes),
            mimeType: 'image/jpeg',
            checksumSha256: hash('sha256', $bytes),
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
        $this->createAuthenticatedClient();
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

    public function testSignedDownloadUrlWorksWithoutJwt(): void
    {
        $this->createAuthenticatedClient(email: 'owner@example.com');
        $other = $this->createUser(email: 'other@example.com');
        $file = $this->bed->uploadTmpImage($this->demoUser->getId());
        $task = $this->bed->createTask(
            ownerId: $this->demoUser->getId(),
            name: 'Shared',
            status: TaskStatusEnum::Active,
            estimateTime: 60,
            users: [
                TaskUserModel::create($this->demoUser->getId(), TaskUserStatusEnum::Active),
                TaskUserModel::create($other->getId(), TaskUserStatusEnum::Active),
            ],
        );
        $this->bed->createAsset(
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
        $parts = parse_url($url);
        self::assertIsArray($parts);
        self::assertIsString($parts['path'] ?? null);

        $signedUrl = $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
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

    private function initUpload(
        string $originalName,
        int $sizeBytes,
        string $mimeType,
        ?string $checksumSha256 = null,
    ): FileUploadTicketModel {
        $this->requestJson(
            $this->client,
            'POST',
            '/api/files/uploads',
            [
                'originalName' => $originalName,
                'sizeBytes' => $sizeBytes,
                'mimeType' => $mimeType,
                'checksumSha256' => $checksumSha256,
            ],
            server: $this->demoAuthorizedServer(),
        );
        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());

        $ticket = $this->decodeModel($this->client, FileUploadTicketModel::class);
        self::assertInstanceOf(FileUploadTicketModel::class, $ticket);

        return $ticket;
    }
}
