<?php

declare(strict_types=1);

namespace App\Application\ValueObject\Common;

use App\Application\Exception\ValidationException;
use LogicException;

final class MoneyVo
{
    /** Column shape of assets.price: decimal(PRECISION, SCALE). */
    public const PRECISION = 10;

    public const SCALE = 2;

    /** Max value for decimal(10, 2): 8 digits before the decimal point. */
    public const MAX_AMOUNT = 99_999_999.99;

    private readonly float $value;

    /**
     * Exception texts are part of the `422` wire contract of the asset endpoints;
     * change them only together with the spec and the tests.
     */
    public function __construct(float $value)
    {
        if (!is_finite($value) || $value < 0) {
            throw new ValidationException('Price must be a non-negative number with up to 2 decimal places.');
        }

        $normalized = round($value, self::SCALE);

        if ($normalized > self::MAX_AMOUNT) {
            throw new ValidationException(sprintf('Price must not exceed %s.', number_format(self::MAX_AMOUNT, self::SCALE, '.', '')));
        }

        $this->value = $normalized;
    }

    /**
     * A trusted source (persistence): an invalid stored value is data corruption,
     * not a client error.
     */
    public static function fromStorage(string $amount): self
    {
        try {
            return new self((float) $amount);
        } catch (ValidationException $exception) {
            throw new LogicException('Corrupt price in storage.', previous: $exception);
        }
    }

    public function toFloat(): float
    {
        return $this->value;
    }

    public function toString(): string
    {
        return number_format($this->value, self::SCALE, '.', '');
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
