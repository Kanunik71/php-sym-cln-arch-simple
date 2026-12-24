<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Routing;

use App\Infrastructure\Routing\FileUploadSignature;
use PHPUnit\Framework\TestCase;

final class FileUploadSignatureTest extends TestCase
{
    public function testMatchesOnlyUnexpiredSignatureForTheSameUpload(): void
    {
        $signature = new FileUploadSignature('test-secret');
        $expiresAt = time() + 60;
        $signed = $signature->sign('upload-1', $expiresAt);

        $this->assertTrue($signature->matches('upload-1', (string) $expiresAt, $signed));
        $this->assertFalse($signature->matches('upload-2', (string) $expiresAt, $signed));

        $expiredAt = time() - 5;
        $expired = $signature->sign('upload-1', $expiredAt);
        $this->assertFalse($signature->matches('upload-1', (string) $expiredAt, $expired));
    }
}
