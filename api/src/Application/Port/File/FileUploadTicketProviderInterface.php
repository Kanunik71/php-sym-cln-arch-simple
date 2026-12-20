<?php

declare(strict_types=1);

namespace App\Application\Port\File;

use App\Application\Model\File\FileUploadModel;
use App\Application\Model\File\Read\FileUploadTicketModel;
use DateTimeImmutable;

/**
 * Issues upload tickets: local adapter returns a signed URL to our PUT endpoint,
 * S3 adapter will return a presigned S3 PUT URL. Application does not know
 * which storage backend is behind the ticket.
 */
interface FileUploadTicketProviderInterface
{
    public function createUploadTicket(FileUploadModel $upload, DateTimeImmutable $expiresAt): FileUploadTicketModel;

    /**
     * Verifies the short-lived signature of a local upload URL.
     */
    public function matches(string $uploadId, ?string $expiresAt, ?string $signature): bool;
}
