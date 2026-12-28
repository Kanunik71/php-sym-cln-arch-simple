<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Application\UseCase\File\Action\FileUploadLocalReceiveUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;

final class FileUploadLocalReceiveUseCaseTest extends DatabaseTestCase
{
    public function testReceivesBytesIntoSignedStagingKey(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel('photo.jpg', strlen($bytes), 'image/jpeg'),
            userId: $user->getId(),
            accountId: $accountId,
        );
        $params = $this->queryParams($ticket->url);

        $this->bed->get(FileUploadLocalReceiveUseCase::class)->execute(
            $ticket->uploadId,
            $params['exp'],
            $params['sig'],
            $bytes,
        );

        $storage = $this->bed->get(FileStorageInterface::class);
        self::assertTrue($storage->exists($ticket->key));
        self::assertNotNull($this->bed->fileUploadRepository()->findById($ticket->uploadId));
    }

    public function testRejectsInvalidSignature(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel('photo.jpg', strlen($bytes), 'image/jpeg'),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $this->expectException(UnauthorizedFileAccessException::class);

        $this->bed->get(FileUploadLocalReceiveUseCase::class)->execute(
            $ticket->uploadId,
            (string) (time() + 60),
            'bad-signature',
            $bytes,
        );
    }

    /** @return array<string, string> */
    private function queryParams(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $params);

        $result = [];
        foreach ($params as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $result[$name] = $value;
            }
        }

        return $result;
    }
}
