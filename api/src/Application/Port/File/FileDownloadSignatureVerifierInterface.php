<?php

declare(strict_types=1);

namespace App\Application\Port\File;

/**
 * Verifies the short-lived signature of a local download URL. S3 presigned
 * download URLs are verified by the object storage itself.
 */
interface FileDownloadSignatureVerifierInterface
{
    public function matches(string $fileId, ?string $expiresAt, ?string $signature): bool;
}
