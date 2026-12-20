<?php

declare(strict_types=1);

namespace App\Application\Model\File;

use App\Application\Enum\File\FileUploadStatusEnum;

/**
 * Minimal fact returned by the upload-session cleanup query.
 */
final readonly class FileUploadCleanupItemModel
{
    public function __construct(
        public string $id,
        public FileUploadStatusEnum $status,
        public string $stagingKey,
    ) {
    }
}
