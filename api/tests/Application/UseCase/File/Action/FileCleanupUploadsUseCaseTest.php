<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\UseCase\File\Action\FileCleanupUploadsUseCase;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Infrastructure\Persistence\Doctrine\Entity\FileUploadEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final class FileCleanupUploadsUseCaseTest extends DatabaseTestCase
{
    public function testDeletesExpiredSessionAndPurgesStagingObject(): void
    {
        $user = $this->bed->seedDefaultUser();
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel('photo.jpg', strlen($bytes), 'image/jpeg'),
            $user->getId(),
        );
        $storage = $this->bed->get(FileStorageInterface::class);
        $storage->write($ticket->key, $bytes);
        $this->expireUpload($ticket->uploadId);

        $deleted = $this->bed->get(FileCleanupUploadsUseCase::class)->execute();

        self::assertSame(1, $deleted);
        self::assertNull($this->bed->get(FileUploadRepositoryInterface::class)->findById($ticket->uploadId));
        self::assertTrue($storage->exists($ticket->key));

        $this->bed->relayOutbox();

        self::assertFalse($storage->exists($ticket->key));
        self::assertFalse($storage->exists(FileModel::storageKey($ticket->uploadId)));
    }

    private function expireUpload(string $uploadId): void
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $sql = strtr(
            'UPDATE {table} SET {expires_at} = :expiresAt, {status} = :status WHERE {id} = :id',
            [
                '{table}' => FileUploadEntity::TABLE,
                '{expires_at}' => FileUploadEntity::COLUMN_EXPIRES_AT,
                '{status}' => FileUploadEntity::COLUMN_STATUS,
                '{id}' => FileUploadEntity::COLUMN_ID,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'expiresAt' => new DateTimeImmutable('-1 hour'),
                'status' => FileUploadStatusEnum::Pending->value,
                'id' => DoctrineUuidUtils::toDatabaseValue($uploadId, $platform),
            ],
            [
                'expiresAt' => Types::DATETIME_IMMUTABLE,
                'status' => ParameterType::STRING,
                'id' => DoctrineUuidUtils::bindingType(),
            ],
        );
    }
}
