<?php

declare(strict_types=1);

namespace App\Application\Model\User\Action;

use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Utils\Wire\InputAssertUtils;

final readonly class UserSwitchAccountModel implements ArrayableModelInterface
{
    public function __construct(
        public string $accountId,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            accountId: InputAssertUtils::requiredUuid($data['accountId'] ?? null, 'accountId'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['accountId' => $this->accountId];
    }
}
