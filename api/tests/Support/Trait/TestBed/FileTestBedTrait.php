<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\TestBed;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Model\File\FileModel;
use App\Application\Model\File\FileUploadModel;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\FileUploadEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

trait FileTestBedTrait
{
    public function fileRepository(): FileRepositoryInterface
    {
        return $this->files;
    }

    public function fileUploadRepository(): FileUploadRepositoryInterface
    {
        return $this->fileUploads;
    }

    /** @param list<string> $fileIds */
    public function expireFiles(array $fileIds): void
    {
        $connection = $this->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $sql = strtr(
            'UPDATE {table} SET {updated_at} = :updatedAt WHERE {id} = :id',
            [
                '{table}' => FileEntity::TABLE,
                '{updated_at}' => FileEntity::COLUMN_UPDATED_AT,
                '{id}' => FileEntity::COLUMN_ID,
            ],
        );

        foreach ($fileIds as $fileId) {
            $connection->executeStatement(
                $sql,
                [
                    'updatedAt' => new DateTimeImmutable('-25 hours'),
                    'id' => DoctrineUuidUtils::toDatabaseValue($fileId, $platform),
                ],
                [
                    'updatedAt' => Types::DATETIME_IMMUTABLE,
                    'id' => DoctrineUuidUtils::bindingType(),
                ],
            );
        }
    }

    public function expireUpload(string $uploadId): void
    {
        $connection = $this->get(EntityManagerInterface::class)->getConnection();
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

    public function uploadTmpImage(
        string $accountId,
        string $ownerId,
        string $originalName = 'avatar.jpg',
    ): FileModel {
        $contents = self::minimalJpegBytes();
        $file = FileModel::create(
            ownerId: $ownerId,
            originalName: $originalName,
            mimeType: 'image/jpeg',
            sizeBytes: strlen($contents),
        );

        return $this->saveUploadedTmpImage($file, $contents);
    }

    public function uploadGlobalTmpImage(string $ownerId, string $originalName = 'avatar.jpg'): FileModel
    {
        return $this->uploadTmpImage('', $ownerId, $originalName);
    }

    public function createCompletedUploadCandidate(
        string $accountId,
        string $ownerId,
        string $originalName = 'avatar.jpg',
    ): FileModel {
        $file = $this->uploadTmpImage($accountId, $ownerId, $originalName);
        $now = new DateTimeImmutable();
        $upload = new FileUploadModel(
            id: $file->id,
            accountId: $accountId,
            ownerId: $ownerId,
            originalName: $file->originalName,
            mimeType: $file->mimeType,
            sizeBytes: $file->sizeBytes,
            stagingKey: FileUploadModel::stagingKey($file->id),
            status: FileUploadStatusEnum::Completed,
            expiresAt: $now,
            createdAt: $file->createdAt,
            updatedAt: $file->updatedAt,
        );
        $this->run(fn (): FileUploadModel => $this->fileUploads->save($upload));

        return $file;
    }

    public function expireCompletedUpload(string $uploadId): void
    {
        $connection = $this->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $sql = strtr(
            'UPDATE {table} SET {updated_at} = :updatedAt WHERE {id} = :id',
            [
                '{table}' => FileUploadEntity::TABLE,
                '{updated_at}' => FileUploadEntity::COLUMN_UPDATED_AT,
                '{id}' => FileUploadEntity::COLUMN_ID,
            ],
        );

        $connection->executeStatement(
            $sql,
            [
                'updatedAt' => new DateTimeImmutable('-25 hours'),
                'id' => DoctrineUuidUtils::toDatabaseValue($uploadId, $platform),
            ],
            [
                'updatedAt' => Types::DATETIME_IMMUTABLE,
                'id' => DoctrineUuidUtils::bindingType(),
            ],
        );
    }

    public function findFileById(string $id): ?FileModel
    {
        return $this->files->findById($id);
    }

    private function saveUploadedTmpImage(FileModel $file, string $contents): FileModel
    {
        /** @var FileModel $saved */
        $saved = $this->run(fn (): FileModel => $this->files->save($file));
        $this->get(FileStorageInterface::class)->write($saved->storageKey, $contents);

        return $saved;
    }

    private static function minimalJpegBytes(): string
    {
        return base64_decode(
            '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDc+LjEyOUHT0tPVl9jX2Nvg4eKz4+UAAAD/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjP/wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCwAB//2Q==',
            true,
        ) ?: '';
    }

    public static function minimalJpeg(): string
    {
        return self::minimalJpegBytes();
    }
}
