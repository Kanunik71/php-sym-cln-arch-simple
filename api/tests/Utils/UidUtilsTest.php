<?php

declare(strict_types=1);

namespace App\Tests\Utils;

use App\Shared\Utils\UidUtils;
use PHPUnit\Framework\TestCase;

final class UidUtilsTest extends TestCase
{
    public function testCanonicalStringNormalizesUuidCase(): void
    {
        self::assertSame(
            '00000000-0000-7000-8000-00000000000a',
            UidUtils::canonicalString('00000000-0000-7000-8000-00000000000A'),
        );
    }

    public function testNilStaysCanonical(): void
    {
        self::assertSame(UidUtils::NIL, UidUtils::canonicalString(UidUtils::nil()));
    }
}
