<?php

declare(strict_types=1);

namespace App\Application\Policy\File;

use App\Application\Exception\ValidationException;

final readonly class UploadFilePolicy
{
    /** @param list<string> $allowedMimeTypes */
    public function __construct(
        private int $maxUploadBytes,
        private array $allowedMimeTypes,
    ) {
    }

    public function assertValidUpload(string $mimeType, int $sizeBytes): void
    {
        if ($sizeBytes <= 0) {
            throw new ValidationException('Uploaded file is empty.');
        }

        if ($sizeBytes > $this->maxUploadBytes) {
            throw new ValidationException(sprintf('Uploaded file exceeds maximum size of %d bytes.', $this->maxUploadBytes));
        }

        if (!in_array($mimeType, $this->allowedMimeTypes, true)) {
            throw new ValidationException(sprintf('Mime type "%s" is not allowed.', $mimeType));
        }
    }
}
