<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Shared\Utils\UidUtils;
use Lexik\Bundle\JWTAuthenticationBundle\Security\User\PayloadAwareUserProviderInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Exception\InvalidArgumentException as InvalidUidException;

final readonly class DoctrineUserProvider implements PayloadAwareUserProviderInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private AccountRepositoryInterface $accountRepository,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $user = $this->userRepository->findById($identifier);

        if ($user === null) {
            throw new UserNotFoundException(sprintf('User "%s" not found.', $identifier));
        }

        $accountId = $user->lastAccountId;
        if ($accountId !== null && $this->accountRepository->findActiveMembership($user->id, $accountId) === null) {
            $accountId = null;
        }

        return new SecurityUser(
            id: $user->id,
            email: $user->email->toString(),
            accountId: $accountId,
            passwordHash: $user->passwordHash,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function loadUserByIdentifierAndPayload(string $identifier, array $payload): UserInterface
    {
        $user = $this->userRepository->findById($identifier);

        if ($user === null) {
            throw new UserNotFoundException(sprintf('User "%s" not found.', $identifier));
        }

        $accountId = $payload['accountId'] ?? null;

        if ($accountId === null) {
            return new SecurityUser(
                id: $user->id,
                email: $user->email->toString(),
                accountId: null,
                passwordHash: $user->passwordHash,
            );
        }

        if (!is_string($accountId)) {
            throw new BadCredentialsException('Invalid account context.');
        }

        try {
            $accountId = UidUtils::canonicalString($accountId);
        } catch (InvalidUidException $exception) {
            throw new BadCredentialsException('Invalid account context.', 0, $exception);
        }

        $membership = $this->accountRepository->findActiveMembership($user->id, $accountId);

        if ($membership === null || $user->lastAccountId !== $accountId) {
            throw new BadCredentialsException('Account context is not available.');
        }

        return new SecurityUser(
            id: $user->id,
            email: $user->email->toString(),
            accountId: $accountId,
            passwordHash: $user->passwordHash,
        );
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof SecurityUser) {
            throw new UserNotFoundException('Invalid user type.');
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return $class === SecurityUser::class || is_subclass_of($class, SecurityUser::class);
    }
}
