<?php

declare(strict_types=1);

namespace App\Application\ValueObject\Common;

use App\Application\Exception\ValidationException;
use App\Application\Utils\Wire\StringAssertUtils;
use LogicException;

final class EmailVo
{
    /** Persisted column max length (users.email). */
    public const MAX_LENGTH = 255;

    private readonly string $value;

    public function __construct(string $value)
    {
        $normalized = strtolower(StringAssertUtils::notBlankMaxLength($value, self::MAX_LENGTH, 'Email'));

        if (filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException('Email is invalid.');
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
            throw new LogicException('Corrupt email in storage.', previous: $exception);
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
