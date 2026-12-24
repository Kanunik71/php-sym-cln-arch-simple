<?php

declare(strict_types=1);

namespace App\Tests\Utils;

use App\Shared\Utils\JitterUtils;
use PHPUnit\Framework\TestCase;

final class JitterUtilsTest extends TestCase
{
    public function testAddJitterStaysWithinBounds(): void
    {
        for ($i = 0; $i < 100; ++$i) {
            $value = JitterUtils::addJitter(100, 10);

            self::assertGreaterThanOrEqual(100, $value);
            self::assertLessThanOrEqual(110, $value);
        }
    }

    public function testAddJitterIsDeterministicWhenPercentIsZero(): void
    {
        self::assertSame(60, JitterUtils::addJitter(60, 0));
        self::assertSame(60, JitterUtils::addJitter(60, -5));
        self::assertSame(0, JitterUtils::addJitter(0, 10));
    }
}
