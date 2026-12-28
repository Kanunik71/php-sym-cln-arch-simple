<?php

declare(strict_types=1);

namespace App\Application\Model\Account;

use App\Application\Utils\Wire\StringAssertUtils;
use App\Application\ValueObject\Account\AccountNameVo;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

/**
 * Persistence model - mirrors accounts table columns (scalars only).
 */
final readonly class AccountModel
{
    public string $name;

    public function __construct(
        public string $id,
        string $name,
        public string $ownerId,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
        $this->name = StringAssertUtils::notBlankMaxLength($name, AccountNameVo::MAX_LENGTH, 'Account name');
    }

    public static function create(string $name, string $ownerId): self
    {
        $now = new DateTimeImmutable();

        return new self(
            id: UidUtils::generateString(),
            name: (new AccountNameVo($name))->toString(),
            ownerId: $ownerId,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public function withName(string $name): self
    {
        return new self(
            id: $this->id,
            name: (new AccountNameVo($name))->toString(),
            ownerId: $this->ownerId,
            createdAt: $this->createdAt,
            updatedAt: new DateTimeImmutable(),
        );
    }
}
