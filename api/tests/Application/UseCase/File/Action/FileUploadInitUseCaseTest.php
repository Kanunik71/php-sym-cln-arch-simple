<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;

final class FileUploadInitUseCaseTest extends DatabaseTestCase
{
    public function testInitCreatesPendingSessionAndReturnsTicket(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $bytes = TestBed::minimalJpeg();

        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel(
                originalName: 'photo.jpg',
                sizeBytes: strlen($bytes),
                mimeType: 'image/jpeg',
            ),
            userId: $user->getId(),
            accountId: $accountId,
        );

        self::assertSame('tmp/'.$ticket->uploadId, $ticket->key);
        self::assertSame('PUT', $ticket->method);
        self::assertSame(['Content-Type' => 'image/jpeg'], $ticket->headers);
        self::assertSame([], $ticket->fields);
        self::assertNull($ticket->fileField);
        self::assertStringContainsString('/api/files/uploads/'.$ticket->uploadId, $ticket->url);

        $upload = $this->bed->fileUploadRepository()->findById($ticket->uploadId);
        self::assertNotNull($upload);
        self::assertSame(FileUploadStatusEnum::Pending, $upload->status);
        self::assertSame($user->getId(), $upload->ownerId);
        self::assertSame($accountId, $upload->accountId);
        self::assertSame($ticket->key, $upload->stagingKey);
    }
}
