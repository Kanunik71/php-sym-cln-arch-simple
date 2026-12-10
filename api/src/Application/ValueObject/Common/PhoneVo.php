<?php

declare(strict_types=1);

namespace App\Application\ValueObject\Common;

use App\Application\Exception\ValidationException;
use App\Application\Utils\Wire\StringAssertUtils;
use LogicException;

final class PhoneVo
{
    /** Persisted column max length (users.phone). */
    public const MAX_LENGTH = 20;

    private readonly string $value;

    public function __construct(string $value)
    {
        $normalized = preg_replace('/[\s\-()]/', '', StringAssertUtils::notBlank($value, 'Phone')) ?? '';
        $normalized = StringAssertUtils::maxLength($normalized, self::MAX_LENGTH, 'Phone');

        if (!preg_match('/^\+[1-9]\d{7,14}$/', $normalized)) {
            throw new ValidationException('Phone must be E.164 (e.g. +79001234567).');
        }

        $this->value = $normalized;
    }

    /**
     * A trusted source (persistence): an invalid stored value is data corruption,
     * not a client error.
     */
    public static function fromStorage(string $value): self
    {
        try {
            return new self($value);
        } catch (ValidationException $exception) {
            throw new LogicException('Corrupt phone in storage.', previous: $exception);
        }
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
