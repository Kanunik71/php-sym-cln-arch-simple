<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\File\Read;

use App\Application\Model\File\Read\FileUploadTicketModel;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FileUploadTicketModelTest extends TestCase
{
    public function testPutTicketOmitsPostFields(): void
    {
        $data = [
            'uploadId' => 'upload-1',
            'key' => 'tmp/upload-1',
            'url' => 'http://localhost/api/files/uploads/upload-1?exp=1&sig=2',
            'method' => 'PUT',
            'headers' => ['Content-Type' => 'image/jpeg'],
            'expiresAt' => '2026-12-23T12:00:00+00:00',
        ];

        $ticket = FileUploadTicketModel::fromArray($data);

        self::assertSame([], $ticket->fields);
        self::assertNull($ticket->fileField);
        self::assertSame($data, $ticket->toArray());
    }

    public function testPostTicketCarriesFormFieldsAndFileField(): void
    {
        $data = [
            'uploadId' => 'upload-1',
            'key' => 'tmp/upload-1',
            'url' => 'https://bucket.s3.amazonaws.com/',
            'method' => 'POST',
            'headers' => [],
            'fields' => [
                'key' => 'tmp/upload-1',
                'policy' => 'base64-policy',
                'x-amz-signature' => 'sig',
            ],
            'fileField' => 'file',
            'expiresAt' => '2026-12-23T12:00:00+00:00',
        ];

        $ticket = FileUploadTicketModel::fromArray($data);

        self::assertSame($data['fields'], $ticket->fields);
        self::assertSame('file', $ticket->fileField);
        self::assertSame([
            'uploadId' => 'upload-1',
            'key' => 'tmp/upload-1',
            'url' => 'https://bucket.s3.amazonaws.com/',
            'method' => 'POST',
            'headers' => [],
            'expiresAt' => '2026-12-23T12:00:00+00:00',
            'fields' => $data['fields'],
            'fileField' => 'file',
        ], $ticket->toArray());
    }

    public function testRejectsNonStringFormFieldValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "fields" must be a string map.');

        FileUploadTicketModel::fromArray([
            'uploadId' => 'upload-1',
            'key' => 'tmp/upload-1',
            'url' => 'https://bucket.s3.amazonaws.com/',
            'method' => 'POST',
            'headers' => [],
            'fields' => ['key' => 123],
            'expiresAt' => '2026-12-23T12:00:00+00:00',
        ]);
    }
}
