<?php

declare(strict_types=1);

namespace App\Application\Model\File\Read;

use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Utils\Wire\InputAssertUtils;
use InvalidArgumentException;

/**
 * Upload instructions returned to the client. The client treats the ticket as
 * a backend-agnostic contract:
 * - method PUT: send the raw file bytes with the given headers;
 * - method POST (presigned POST): build multipart/form-data with every field
 *   from `fields` and append the file as the last part under `fileField`.
 */
final readonly class FileUploadTicketModel implements ArrayableModelInterface
{
    /**
     * @param array<string, string> $headers
     * @param array<string, string> $fields
     */
    public function __construct(
        public string $uploadId,
        public string $key,
        public string $url,
        public string $method,
        public array $headers,
        public string $expiresAt,
        public array $fields = [],
        public ?string $fileField = null,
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

        $rawFields = InputAssertUtils::optionalArray($data['fields'] ?? null, 'fields') ?? [];
        $fields = [];

        foreach ($rawFields as $name => $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('Field "fields" must be a string map.');
            }

            $fields[$name] = $value;
        }

        return new self(
            uploadId: InputAssertUtils::requiredString($data['uploadId'] ?? null, 'uploadId'),
            key: InputAssertUtils::requiredString($data['key'] ?? null, 'key'),
            url: InputAssertUtils::requiredString($data['url'] ?? null, 'url'),
            method: InputAssertUtils::requiredString($data['method'] ?? null, 'method'),
            headers: $headers,
            expiresAt: InputAssertUtils::requiredString($data['expiresAt'] ?? null, 'expiresAt'),
            fields: $fields,
            fileField: InputAssertUtils::optionalString($data['fileField'] ?? null, 'fileField'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'uploadId' => $this->uploadId,
            'key' => $this->key,
            'url' => $this->url,
            'method' => $this->method,
            'headers' => $this->headers,
            'expiresAt' => $this->expiresAt,
        ];

        if ($this->fields !== []) {
            $data['fields'] = $this->fields;
        }

        if ($this->fileField !== null) {
            $data['fileField'] = $this->fileField;
        }

        return $data;
    }
}
