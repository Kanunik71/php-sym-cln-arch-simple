<?php

declare(strict_types=1);

namespace App\Application\Event\User;

use App\Application\Utils\Wire\InputAssertUtils;

final readonly class UserUpdatedEvent
{
    public function __construct(
        public string $userId,
        public string $accountId,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            userId: InputAssertUtils::requiredString($data['userId'] ?? null, 'userId'),
            accountId: InputAssertUtils::requiredUuid($data['accountId'] ?? null, 'accountId'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'userId' => $this->userId,
            'accountId' => $this->accountId,
        ];
    }
}
