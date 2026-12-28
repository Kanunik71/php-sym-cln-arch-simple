<?php

declare(strict_types=1);

namespace App\Application\Model\Account\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Utils\Wire\InputAssertUtils;
use App\Application\ValueObject\Common\EmailVo;
use InvalidArgumentException;

final readonly class AccountMemberAddModel implements ArrayableModelInterface
{
    public function __construct(
        public EmailVo $email,
        public AccountRoleEnum $role = AccountRoleEnum::Member,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        $role = $data['role'] ?? null;

        if ($role === null) {
            $parsedRole = AccountRoleEnum::Member;
        } elseif (is_string($role)) {
            $parsedRole = AccountRoleEnum::tryFrom($role)
                ?? throw new InvalidArgumentException('Field "role" must be one of: admin, member.');
        } else {
            throw new InvalidArgumentException('Field "role" must be a string.');
        }

        if ($parsedRole === AccountRoleEnum::Owner) {
            throw new InvalidArgumentException('Field "role" must be one of: admin, member.');
        }

        return new self(
            email: new EmailVo(InputAssertUtils::requiredString($data['email'] ?? null, 'email')),
            role: $parsedRole,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'email' => $this->email->toString(),
            'role' => $this->role->value,
        ];
    }
}
