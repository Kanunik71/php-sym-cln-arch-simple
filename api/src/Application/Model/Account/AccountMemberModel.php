<?php

declare(strict_types=1);

namespace App\Application\Model\Account;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

/**
 * Persistence model - mirrors account_users table columns.
 */
final readonly class AccountMemberModel
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $userId,
        public AccountRoleEnum $role,
        public DateTimeImmutable $createdAt,
    ) {
    }

    public static function create(string $accountId, string $userId, AccountRoleEnum $role): self
    {
        return new self(
            id: UidUtils::generateString(),
            accountId: $accountId,
            userId: $userId,
            role: $role,
            createdAt: new DateTimeImmutable(),
        );
    }
}
