<?php

declare(strict_types=1);

namespace App\Application\Model\File\Read;

use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Utils\Wire\InputAssertUtils;
use InvalidArgumentException;

final readonly class FileUploadTicketModel implements ArrayableModelInterface
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $uploadId,
        public string $key,
        public string $url,
        public string $method,
        public array $headers,
        public string $expiresAt,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        $rawHeaders = InputAssertUtils::optionalArray($data['headers'] ?? null, 'headers') ?? [];
        $headers = [];

        foreach ($rawHeaders as $name => $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('Field "headers" must be a string map.');
            }

            $headers[$name] = $value;
        }

        return new self(
            uploadId: InputAssertUtils::requiredString($data['uploadId'] ?? null, 'uploadId'),
            key: InputAssertUtils::requiredString($data['key'] ?? null, 'key'),
            url: InputAssertUtils::requiredString($data['url'] ?? null, 'url'),
            method: InputAssertUtils::requiredString($data['method'] ?? null, 'method'),
            headers: $headers,
            expiresAt: InputAssertUtils::requiredString($data['expiresAt'] ?? null, 'expiresAt'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'uploadId' => $this->uploadId,
            'key' => $this->key,
            'url' => $this->url,
            'method' => $this->method,
            'headers' => $this->headers,
            'expiresAt' => $this->expiresAt,
        ];
    }
}
