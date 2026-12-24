<?php

declare(strict_types=1);

namespace App\Infrastructure\Routing;

use App\Application\Port\File\FileUploadSignatureVerifierInterface;

final readonly class FileUploadSignature implements FileUploadSignatureVerifierInterface
{
    public function __construct(
        private string $secret,
    ) {
    }

    public function sign(string $uploadId, int $expiresAt): string
    {
        return hash_hmac('sha256', 'upload|'.$uploadId.'|'.$expiresAt, $this->secret);
    }

    public function matches(string $uploadId, ?string $expiresAt, ?string $signature): bool
    {
        if ($expiresAt === null || $signature === null || !ctype_digit($expiresAt)) {
            return false;
        }

        $expiresAtInt = (int) $expiresAt;
        if ($expiresAtInt <= time()) {
            return false;
        }

        $expected = $this->sign($uploadId, $expiresAtInt);

        return strlen($signature) === strlen($expected) && hash_equals($expected, $signature);
    }
}
