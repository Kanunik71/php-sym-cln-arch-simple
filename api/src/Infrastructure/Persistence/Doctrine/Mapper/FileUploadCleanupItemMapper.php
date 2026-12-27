<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Mapper;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Model\File\FileUploadCleanupItemModel;
use App\Infrastructure\Persistence\Doctrine\Entity\FileUploadEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use LogicException;

/**
 * Maps `file_uploads ... RETURNING id, status, staging_key` rows to cleanup items.
 */
final readonly class FileUploadCleanupItemMapper
{
    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<FileUploadCleanupItemModel>
     */
    public function toModels(array $rows, AbstractPlatform $platform): array
    {
        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->toModel($row, $platform);
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function toModel(array $row, AbstractPlatform $platform): FileUploadCleanupItemModel
    {
        $id = DoctrineUuidUtils::binaryToString($row[FileUploadEntity::COLUMN_ID] ?? null, $platform);
        $statusValue = $row[FileUploadEntity::COLUMN_STATUS] ?? null;
        $stagingKey = $row[FileUploadEntity::COLUMN_STAGING_KEY] ?? null;

        if (!is_string($statusValue) || !is_string($stagingKey)) {
            throw new LogicException('Expected status and staging key strings from file_uploads.');
        }

        return new FileUploadCleanupItemModel(
            id: $id,
            status: FileUploadStatusEnum::from($statusValue),
            stagingKey: $stagingKey,
        );
    }
}
