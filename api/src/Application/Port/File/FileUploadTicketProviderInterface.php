<?php

declare(strict_types=1);

namespace App\Application\Port\File;

use App\Application\Model\File\FileUploadModel;
use App\Application\Model\File\Read\FileUploadTicketModel;
use DateTimeImmutable;

/**
 * Issues upload tickets for the configured storage backend.
 *
 * Local adapter returns a signed URL to our direct-upload endpoint; an S3
 * adapter returns a presigned S3 POST URL with form fields (conditions such as
 * key, Content-Type and content-length-range are encoded in the signed policy).
 * Application does not know which storage backend is behind the ticket.
 */
interface FileUploadTicketProviderInterface
{
    public function createUploadTicket(FileUploadModel $upload, DateTimeImmutable $expiresAt): FileUploadTicketModel;
}
