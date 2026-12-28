<?php

declare(strict_types=1);

namespace App\Application\Model\Account\Read;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Utils\Wire\InputAssertUtils;

final readonly class AccountViewModel implements ArrayableModelInterface
{
    public function __construct(
        public string $id,
        public string $name,
        public string $ownerId,
        public AccountRoleEnum $role,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            id: InputAssertUtils::requiredString($data['id'] ?? null, 'id'),
            name: InputAssertUtils::requiredString($data['name'] ?? null, 'name'),
            ownerId: InputAssertUtils::requiredString($data['ownerId'] ?? null, 'ownerId'),
            role: InputAssertUtils::requiredEnum($data['role'] ?? null, 'role', AccountRoleEnum::class),
            createdAt: InputAssertUtils::requiredString($data['createdAt'] ?? null, 'createdAt'),
            updatedAt: InputAssertUtils::requiredString($data['updatedAt'] ?? null, 'updatedAt'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'ownerId' => $this->ownerId,
            'role' => $this->role->value,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
