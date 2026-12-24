<?php

declare(strict_types=1);

namespace App\Shared\Utils;

/**
 * Random spread for background work: pauses between batches and retry-delay
 * jitter so parallel workers do not hit the database or broker in lockstep.
 * A non-positive limit disables the randomness (tests).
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

    /**
     * Adds a random 0..$percent % on top of the value. A non-positive percent
     * returns the value unchanged.
     */
    public static function addJitter(int $value, int $percent = 10): int
    {
        if ($value <= 0 || $percent <= 0) {
            return $value;
        }

        $max = intdiv($value * $percent, 100);

        return $max > 0 ? $value + random_int(0, $max) : $value;
    }
}
