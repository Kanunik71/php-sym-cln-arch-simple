<?php

declare(strict_types=1);

namespace App\Application\Port\File;

/**
 * Verifies the short-lived signature of a local direct-upload URL. S3
 * presigned uploads are verified by the object storage itself.
 */
interface FileUploadSignatureVerifierInterface
{
    public function matches(string $uploadId, ?string $expiresAt, ?string $signature): bool;
}
