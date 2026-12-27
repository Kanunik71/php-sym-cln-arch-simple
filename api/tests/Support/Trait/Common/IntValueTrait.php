<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\Common;

use LogicException;

trait IntValueTrait
{
    protected static function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new LogicException('Expected an integer count.');
    }
}
