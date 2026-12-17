<?php

declare(strict_types=1);

namespace App\Shared\Utils;

/**
 * Random pause between background batches so parallel workers do not hit the
 * database in lockstep. A non-positive limit disables the pause (tests).
 */
final class JitterUtils
{
    public static function pause(int $maxJitterMs): void
    {
        if ($maxJitterMs <= 0) {
            return;
        }

        usleep(random_int(0, $maxJitterMs * 1000));
    }
}
