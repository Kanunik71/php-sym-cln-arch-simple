<?php

declare(strict_types=1);

namespace App\Application\Model\File\Action;

use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Utils\Wire\InputAssertUtils;

final readonly class FileUploadInitModel implements ArrayableModelInterface
{
    public function __construct(
        public string $originalName,
        public int $sizeBytes,
        public string $mimeType,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            originalName: InputAssertUtils::requiredString($data['originalName'] ?? null, 'originalName'),
            sizeBytes: InputAssertUtils::requiredInt($data['sizeBytes'] ?? null, 'sizeBytes'),
            mimeType: InputAssertUtils::requiredString($data['mimeType'] ?? null, 'mimeType'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'originalName' => $this->originalName,
            'sizeBytes' => $this->sizeBytes,
            'mimeType' => $this->mimeType,
        ];
    }
}
