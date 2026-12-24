<?php

declare(strict_types=1);

namespace App\Application\Port\File;

/**
 * Builds ready-to-use download URLs returned in response models.
 *
 * Local adapter returns a signed URL to our download endpoint; an S3 adapter
 * returns a direct presigned GET (or CDN) URL. The client treats the URL as a
 * bearer link valid until its TTL expires.
 */
interface FileDownloadUrlProviderInterface
{
    public function buildDownloadUrl(string $fileId): string;

    public function buildDownloadUrlOrNull(?string $fileId): ?string;
}
