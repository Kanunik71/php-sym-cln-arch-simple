<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\File;

use App\Application\Exception\ValidationException;
use App\Application\Model\File\FileModel;
use PHPUnit\Framework\TestCase;

final class FileModelTest extends TestCase
{
    public function testCreateUsesFilesStorageKey(): void
    {
        $file = FileModel::create(
            ownerId: 'user-1',
            originalName: 'avatar.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: 1024,
        );

        $this->assertSame(FileModel::storageKey($file->id), $file->storageKey);
        $this->assertSame('files/'.$file->id, $file->storageKey);
    }

    public function testCreateRejectsNonPositiveSize(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('File size must be positive.');

        FileModel::create(
            ownerId: 'user-1',
            originalName: 'avatar.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: 0,
        );
    }

    public function testCreateRejectsOriginalNameExceedingMaxLength(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(sprintf(
            'File original name must not exceed %d characters.',
            FileModel::ORIGINAL_NAME_MAX_LENGTH,
        ));

        FileModel::create(
            ownerId: 'user-1',
            originalName: str_repeat('a', FileModel::ORIGINAL_NAME_MAX_LENGTH + 1).'.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: 10,
        );
    }
}
