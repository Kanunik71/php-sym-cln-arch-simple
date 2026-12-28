<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Application\Port\Security\AccountAwareUserInterface;
use LogicException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class SecurityUser implements UserInterface, PasswordAuthenticatedUserInterface, AccountAwareUserInterface
{
    public function __construct(
        private string $id,
        private string $email,
        private ?string $accountId = null,
        private string $passwordHash = '',
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getAccountId(): ?string
    {
        return $this->accountId;
    }

    /** @return non-empty-string */
    public function getUserIdentifier(): string
    {
        if ($this->id === '') {
            throw new LogicException('User identifier cannot be empty.');
        }

        return $this->id;
    }

    public function getPassword(): string
    {
        return $this->passwordHash;
    }

    public function getRoles(): array
    {
        if ($this->accountId !== null && $this->accountId !== '') {
            return ['ROLE_USER', 'ROLE_ACCOUNT'];
        }

        return ['ROLE_USER'];
    }

    public function eraseCredentials(): void
    {
    }
}
