<?php

declare(strict_types=1);

namespace App\Application\Model\Account\Action;

use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\ValueObject\Account\AccountNameVo;
use InvalidArgumentException;

final readonly class AccountCreateModel implements ArrayableModelInterface
{
    public function __construct(
        public AccountNameVo $name,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        $rawName = $data['name'] ?? null;

        if (!is_string($rawName)) {
            throw new InvalidArgumentException('Field "name" is required.');
        }

        return new self(name: new AccountNameVo($rawName));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['name' => $this->name->toString()];
    }
}
