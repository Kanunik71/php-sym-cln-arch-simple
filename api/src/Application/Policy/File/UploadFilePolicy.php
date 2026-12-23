<?php

declare(strict_types=1);

namespace App\Application\Policy\File;

final readonly class UploadFilePolicy
{
    /** @param list<string> $allowedMimeTypes */
    public function __construct(
        private int $maxUploadBytes,
        private array $allowedMimeTypes,
    ) {
    }

    public function validate(string $mimeType, int $sizeBytes): ?string
    {
        if ($sizeBytes <= 0) {
            return 'Uploaded file is empty.';
        }

        if ($sizeBytes > $this->maxUploadBytes) {
            return sprintf('Uploaded file exceeds maximum size of %d bytes.', $this->maxUploadBytes);
        }

        if (!in_array($mimeType, $this->allowedMimeTypes, true)) {
            return sprintf('Mime type "%s" is not allowed.', $mimeType);
        }

        return null;
    }
}
