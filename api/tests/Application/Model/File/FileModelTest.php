<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\File;

use App\Application\Enum\File\FileStatusEnum;
use App\Application\Exception\ValidationException;
use App\Application\Model\File\FileModel;
use PHPUnit\Framework\TestCase;

final class FileModelTest extends TestCase
{
    public function testCreateTemporaryUsesFilesStorageKey(): void
    {
        $file = FileModel::createTemporary(
            ownerId: 'user-1',
            originalName: 'avatar.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: 1024,
        );

        $this->assertSame(FileStatusEnum::Temporary, $file->status);
        $this->assertSame(FileModel::storageKey($file->id), $file->storageKey);
        $this->assertSame('files/'.$file->id, $file->storageKey);
    }

    public function testPromotedToPermanentKeepsStorageKey(): void
    {
        $file = FileModel::createTemporary(
            ownerId: 'user-1',
            originalName: 'avatar.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: 1024,
            accountId: 'account-1',
        );

        $promoted = $file->promotedToPermanent();

        $this->assertSame(FileStatusEnum::Permanent, $promoted->status);
        $this->assertSame($file->storageKey, $promoted->storageKey);
        $this->assertSame('account-1', $promoted->accountId);
        $this->assertSame(FileStatusEnum::Temporary, $file->status);
        $this->assertFalse($promoted->isGlobal());
    }

    public function testAsGlobalPermanentMakesFileGlobalAndPermanent(): void
    {
        $file = FileModel::createTemporary(
            ownerId: 'user-1',
            originalName: 'avatar.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: 1024,
            accountId: 'account-1',
        );

        $global = $file->asGlobalPermanent();

        $this->assertSame(FileStatusEnum::Permanent, $global->status);
        $this->assertNull($global->accountId);
        $this->assertTrue($global->isGlobal());
        $this->assertSame($file->storageKey, $global->storageKey);
        $this->assertFalse($file->isGlobal());
    }

    public function testCreateTemporaryRejectsNonPositiveSize(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('File size must be positive.');

        FileModel::createTemporary(
            ownerId: 'user-1',
            originalName: 'avatar.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: 0,
        );
    }

    public function testCreateTemporaryRejectsOriginalNameExceedingMaxLength(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(sprintf(
            'File original name must not exceed %d characters.',
            FileModel::ORIGINAL_NAME_MAX_LENGTH,
        ));

        FileModel::createTemporary(
            ownerId: 'user-1',
            originalName: str_repeat('a', FileModel::ORIGINAL_NAME_MAX_LENGTH + 1).'.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: 10,
        );
    }
}
