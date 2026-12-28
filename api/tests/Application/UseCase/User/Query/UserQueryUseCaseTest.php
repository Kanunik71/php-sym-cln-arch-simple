<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Query;

use App\Application\Exception\User\UserNotFoundException;
use App\Application\UseCase\User\Query\UserQueryUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsUserModelTrait;

final class UserQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsUserModelTrait;

    public function testReturnsMappedUser(): void
    {
        $user = $this->bed->createUser(
            email: 'demo@example.com',
            fname: 'Demo',
            lname: 'User',
            city: 'Paris',
        );
        $accountId = $this->bed->createOwnedAccount($user);

        $getUser = $this->bed->get(UserQueryUseCase::class);

        $result = $getUser->execute(userId: $user->getId(), accountId: $accountId);

        $this->assertUserModelMatches($user, $result);
    }

    public function testReturnsAnotherUser(): void
    {
        $owner = $this->bed->createUser(email: 'demo@example.com');
        $accountId = $this->bed->createOwnedAccount($owner);
        $otherUser = $this->bed->createUser(
            email: 'other@example.com',
            fname: 'Other',
            lname: 'User',
        );
        $this->bed->addAccountMember($accountId, $otherUser->getId());

        $getUser = $this->bed->get(UserQueryUseCase::class);

        $result = $getUser->execute(userId: $otherUser->getId(), accountId: $accountId);

        $this->assertSame($otherUser->getEmail()->toString(), $result->email);
        $this->assertUserModelMatches($otherUser, $result);
    }

    public function testThrowsWhenUserOutsideCurrentAccount(): void
    {
        $owner = $this->bed->createUser(email: 'demo@example.com');
        $accountId = $this->bed->createOwnedAccount($owner);
        $outsider = $this->bed->createUser(email: 'outsider@example.com');

        $getUser = $this->bed->get(UserQueryUseCase::class);

        $this->expectException(UserNotFoundException::class);

        $getUser->execute(userId: $outsider->getId(), accountId: $accountId);
    }

    public function testThrowsWhenUserNotFound(): void
    {
        $owner = $this->bed->createUser(email: 'demo@example.com');
        $accountId = $this->bed->createOwnedAccount($owner);
        $getUser = $this->bed->get(UserQueryUseCase::class);

        $this->expectException(UserNotFoundException::class);

        $getUser->execute(userId: UidUtils::nil(), accountId: $accountId);
    }
}
