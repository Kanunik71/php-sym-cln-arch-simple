<?php

declare(strict_types=1);

namespace App\Application\Model\User\Action;

use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Utils\Wire\InputAssertUtils;
use App\Application\ValueObject\Common\EmailVo;

final readonly class UserLoginModel implements ArrayableModelInterface
{
    public function __construct(
        public EmailVo $email,
        public string $password,
        public ?string $accountId = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            email: new EmailVo(InputAssertUtils::requiredString($data['email'] ?? null, 'email')),
            password: InputAssertUtils::requiredPassword($data['password'] ?? null, 'password'),
            accountId: InputAssertUtils::optionalUuid($data['accountId'] ?? null, 'accountId'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'email' => $this->email->toString(),
            'password' => $this->password,
            'accountId' => $this->accountId,
        ];
    }
}
