<?php

declare(strict_types=1);

namespace App\Application\ValueObject\Account;

use App\Application\Exception\ValidationException;
use App\Application\Utils\Wire\StringAssertUtils;
use LogicException;

final class AccountNameVo
{
    /** Persisted column max length (accounts.name). */
    public const MAX_LENGTH = 255;

    private readonly string $value;

    public function __construct(string $value)
    {
        $this->value = StringAssertUtils::notBlankMaxLength($value, self::MAX_LENGTH, 'Account name');
    }

    /**
     * A trusted source: an invalid stored value is data corruption, not a client error.
     */
    public static function fromStorage(string $value): self
    {
        try {
            return new self($value);
        } catch (ValidationException $exception) {
            throw new LogicException('Corrupt account name in storage.', previous: $exception);
        }
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
