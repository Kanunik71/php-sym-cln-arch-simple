<?php

declare(strict_types=1);

namespace App\Application\Model\Account\Read;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Utils\Wire\InputAssertUtils;

final readonly class AccountMemberViewModel implements ArrayableModelInterface
{
    public function __construct(
        public string $userId,
        public string $email,
        public AccountRoleEnum $role,
        public string $createdAt,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            userId: InputAssertUtils::requiredString($data['userId'] ?? null, 'userId'),
            email: InputAssertUtils::requiredString($data['email'] ?? null, 'email'),
            role: InputAssertUtils::requiredEnum($data['role'] ?? null, 'role', AccountRoleEnum::class),
            createdAt: InputAssertUtils::requiredString($data['createdAt'] ?? null, 'createdAt'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'userId' => $this->userId,
            'email' => $this->email,
            'role' => $this->role->value,
            'createdAt' => $this->createdAt,
        ];
    }
}
