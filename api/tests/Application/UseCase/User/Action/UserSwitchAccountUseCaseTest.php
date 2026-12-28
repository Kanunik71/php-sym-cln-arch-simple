<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Action;

use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Model\User\Action\UserSwitchAccountModel;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\UseCase\User\Action\UserSwitchAccountUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

final class UserSwitchAccountUseCaseTest extends DatabaseTestCase
{
    public function testSwitchesAccount(): void
    {
        $user = $this->bed->createUser(email: 'switch@example.com');
        $accountA = $this->bed->createOwnedAccount($user, 'A');
        $accountB = $this->bed->createAccountFor($user->getId(), 'B');

        $result = $this->bed->get(UserSwitchAccountUseCase::class)->execute(
            new UserSwitchAccountModel($accountB),
            currentUserId: $user->getId(),
        );

        self::assertSame($accountB, $result->accountId);
        self::assertNotSame('', $result->token);
        self::assertNotSame('', $result->refreshToken);

        $payload = $this->jwtPayload($result->token);
        self::assertSame($accountB, $payload['accountId']);
        self::assertSame(['ROLE_USER', 'ROLE_ACCOUNT'], $payload['roles']);

        $this->bed->clear();
        $stored = $this->bed->findUserById($user->getId());
        self::assertSame($accountB, $stored?->lastAccountId);
        self::assertNotNull(
            $this->bed->refreshTokenRepository()
                ->findByHash(RefreshTokenService::hash($result->refreshToken)),
        );
        self::assertNotSame('', $accountA);
    }

    public function testAllowsAccountlessUser(): void
    {
        $user = $this->bed->createUser(email: 'accountless-switch@example.com');
        $accountId = $this->bed->createAccountFor($user->getId(), 'Joined');

        $result = $this->bed->get(UserSwitchAccountUseCase::class)->execute(
            new UserSwitchAccountModel($accountId),
            currentUserId: $user->getId(),
        );

        self::assertSame($accountId, $result->accountId);
        $this->bed->clear();
        self::assertSame($accountId, $this->bed->findUserById($user->getId())?->lastAccountId);
    }

    public function testThrowsWhenNotMember(): void
    {
        $user = $this->bed->createUser(email: 'outsider@example.com');
        $other = $this->bed->createUser(email: 'other@example.com');
        $foreignAccountId = $this->bed->createOwnedAccount($other, 'Foreign');

        $this->expectException(AccountNotFoundException::class);

        $this->bed->get(UserSwitchAccountUseCase::class)->execute(
            new UserSwitchAccountModel($foreignAccountId),
            currentUserId: $user->getId(),
        );
    }

    public function testThrowsWhenAccountDeleted(): void
    {
        $user = $this->bed->createUser(email: 'deleted-account@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'Account');
        $account = $this->bed->accountRepository()->findById($accountId);
        self::assertNotNull($account);
        $this->bed->run(fn () => $this->bed->accountRepository()->softDelete($account));

        $this->expectException(AccountNotFoundException::class);

        $this->bed->get(UserSwitchAccountUseCase::class)->execute(
            new UserSwitchAccountModel($accountId),
            currentUserId: $user->getId(),
        );
    }

    public function testThrowsWhenAccountMissing(): void
    {
        $user = $this->bed->createUser(email: 'missing-account@example.com');

        $this->expectException(AccountNotFoundException::class);

        $this->bed->get(UserSwitchAccountUseCase::class)->execute(
            new UserSwitchAccountModel(UidUtils::nil()),
            currentUserId: $user->getId(),
        );
    }

    /** @return array<string, mixed> */
    private function jwtPayload(string $token): array
    {
        $parts = explode('.', $token);
        self::assertCount(3, $parts);
        $decoded = base64_decode(strtr($parts[1], '-_', '+/'), true);
        self::assertIsString($decoded);
        $payload = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        /** @var array<string, mixed> $result */
        $result = $payload;

        return $result;
    }
}
