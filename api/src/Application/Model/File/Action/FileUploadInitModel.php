<?php

declare(strict_types=1);

namespace App\Application\Model\File\Action;

use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Utils\Wire\InputAssertUtils;
use InvalidArgumentException;

final readonly class FileUploadInitModel implements ArrayableModelInterface
{
    public ?string $checksumSha256;

    public function __construct(
        public string $originalName,
        public int $sizeBytes,
        public string $mimeType,
        ?string $checksumSha256 = null,
    ) {
        if ($checksumSha256 !== null && preg_match('/^[0-9a-fA-F]{64}$/', $checksumSha256) !== 1) {
            throw new InvalidArgumentException('Field "checksumSha256" must be a 64-character hex string.');
        }

        $this->checksumSha256 = $checksumSha256 !== null ? strtolower($checksumSha256) : null;
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        $checksum = InputAssertUtils::optionalString($data['checksumSha256'] ?? null, 'checksumSha256');

        return new self(
            originalName: InputAssertUtils::requiredString($data['originalName'] ?? null, 'originalName'),
            sizeBytes: InputAssertUtils::requiredInt($data['sizeBytes'] ?? null, 'sizeBytes'),
            mimeType: InputAssertUtils::requiredString($data['mimeType'] ?? null, 'mimeType'),
            checksumSha256: $checksum !== null ? strtolower($checksum) : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'originalName' => $this->originalName,
            'sizeBytes' => $this->sizeBytes,
            'mimeType' => $this->mimeType,
            'checksumSha256' => $this->checksumSha256,
        ];
    }
}
