<?php

declare(strict_types=1);

namespace App\Application\Event\User;

use App\Application\Utils\Wire\InputAssertUtils;

final readonly class UserRegisteredEvent
{
    public function __construct(
        public string $userId,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static
    {
        return new self(
            userId: InputAssertUtils::requiredString($data['userId'] ?? null, 'userId'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'userId' => $this->userId,
        ];
    }
}
