<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Action;

use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\User\InvalidCredentialsException;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\UseCase\User\Action\UserLoginUseCase;
use App\Application\ValueObject\Common\EmailVo;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

final class UserLoginUseCaseTest extends DatabaseTestCase
{
    public function testCreatesTokenPairForValidCredentials(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com', password: 'secret123');

        $result = $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(email: new EmailVo('john@example.com'), password: 'secret123'),
        );

        $this->assertNotEmpty($result->token);
        $this->assertNotEmpty($result->refreshToken);
        $this->assertSame('Bearer', $result->tokenType);
        $this->assertSame(900, $result->expiresIn);
        $this->assertNull($result->accountId);

        $stored = $this->bed->refreshTokenRepository()
            ->findByHash(RefreshTokenService::hash($result->refreshToken));
        self::assertNotNull($stored);
        self::assertSame($user->getId(), $stored->userId);
        self::assertNull($stored->accountId);
        $this->bed->clear();
        self::assertNull($this->bed->findUserById($user->getId())?->lastAccountId);
    }

    public function testUsesLastAccountIdWhenValid(): void
    {
        $user = $this->bed->createUser(email: 'last@example.com', password: 'secret123');
        $accountId = $this->bed->createOwnedAccount($user, 'Owned');

        $result = $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(email: new EmailVo('last@example.com'), password: 'secret123'),
        );

        self::assertSame($accountId, $result->accountId);
        $stored = $this->bed->refreshTokenRepository()
            ->findByHash(RefreshTokenService::hash($result->refreshToken));
        self::assertNotNull($stored);
        self::assertSame($accountId, $stored->accountId);
    }

    public function testUsesExplicitAccountIdAndUpdatesLastAccountId(): void
    {
        $user = $this->bed->createUser(email: 'explicit@example.com', password: 'secret123');
        $accountA = $this->bed->createOwnedAccount($user, 'A');
        $accountB = $this->bed->createAccountFor($user->getId(), 'B');

        $result = $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(
                email: new EmailVo('explicit@example.com'),
                password: 'secret123',
                accountId: $accountB,
            ),
        );

        self::assertSame($accountB, $result->accountId);
        $this->bed->clear();
        self::assertSame($accountB, $this->bed->findUserById($user->getId())?->lastAccountId);
        self::assertNotSame('', $accountA);
    }

    public function testFallsBackToAccountlessWhenLastAccountIdIsInvalid(): void
    {
        $user = $this->bed->createUser(email: 'stale@example.com', password: 'secret123');
        $accountId = $this->bed->createOwnedAccount($user, 'Deleted');
        $account = $this->bed->accountRepository()->findById($accountId);
        self::assertNotNull($account);
        $this->bed->run(function () use ($account, $user): void {
            $this->bed->accountRepository()->softDelete($account);
            $this->bed->userRepository()->updateLastAccountId($user->getId(), $account->id);
        });

        $result = $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(email: new EmailVo('stale@example.com'), password: 'secret123'),
        );

        self::assertNull($result->accountId);
        $this->bed->clear();
        self::assertNull($this->bed->findUserById($user->getId())?->lastAccountId);
    }

    public function testFallsBackToAccountlessWhenLastAccountIdIsNotAMembership(): void
    {
        $user = $this->bed->createUser(email: 'nomember@example.com', password: 'secret123');
        $this->bed->run(fn () => $this->bed->userRepository()->updateLastAccountId(
            $user->getId(),
            UidUtils::generateString(),
        ));

        $result = $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(email: new EmailVo('nomember@example.com'), password: 'secret123'),
        );

        self::assertNull($result->accountId);
        $this->bed->clear();
        self::assertNull($this->bed->findUserById($user->getId())?->lastAccountId);
    }

    public function testThrowsWhenExplicitAccountIsForeign(): void
    {
        $this->bed->createUser(email: 'john@example.com', password: 'secret123');
        $other = $this->bed->createUser(email: 'other@example.com');
        $foreignAccountId = $this->bed->createOwnedAccount($other, 'Foreign');

        $this->expectException(AccountNotFoundException::class);

        $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(
                email: new EmailVo('john@example.com'),
                password: 'secret123',
                accountId: $foreignAccountId,
            ),
        );
    }

    public function testThrowsWhenPasswordIsWrong(): void
    {
        $this->bed->createUser(email: 'john@example.com', password: 'secret123');

        $this->expectException(InvalidCredentialsException::class);

        $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(email: new EmailVo('john@example.com'), password: 'wrong-password'),
        );
    }

    public function testThrowsWhenEmailIsUnknown(): void
    {
        $this->expectException(InvalidCredentialsException::class);

        $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(email: new EmailVo('nobody@example.com'), password: 'secret123'),
        );
    }
}
