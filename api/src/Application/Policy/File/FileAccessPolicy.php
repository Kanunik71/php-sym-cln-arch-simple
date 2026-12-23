<?php

declare(strict_types=1);

namespace App\Application\Policy\File;

use App\Application\Model\File\FileModel;

final readonly class FileAccessPolicy
{
    public function canAccess(FileModel $file, string $userId): bool
    {
        return $file->ownerId === $userId;
    }
}
