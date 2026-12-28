<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Account\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\Account\UnauthorizedAccountAccessException;
use App\Application\Model\Account\Action\AccountUpdateModel;
use App\Application\UseCase\Account\Action\AccountUpdateUseCase;
use App\Application\ValueObject\Account\AccountNameVo;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

final class AccountUpdateUseCaseTest extends DatabaseTestCase
{
    public function testRenamesByOwner(): void
    {
        $user = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'Old');

        $view = $this->bed->get(AccountUpdateUseCase::class)->execute(
            new AccountUpdateModel(new AccountNameVo('New')),
            accountId: $accountId,
            currentUserId: $user->getId(),
        );

        self::assertSame($accountId, $view->id);
        self::assertSame('New', $view->name);
        self::assertSame(AccountRoleEnum::Owner, $view->role);

        $this->bed->clear();
        self::assertSame('New', $this->bed->accountRepository()->findById($accountId)?->name);
    }

    public function testAdminCannotRename(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Old');
        $admin = $this->bed->createUser(email: 'admin@example.com');
        $this->bed->addAccountMember($accountId, $admin->getId(), AccountRoleEnum::Admin);

        $this->expectException(UnauthorizedAccountAccessException::class);

        try {
            $this->bed->get(AccountUpdateUseCase::class)->execute(
                new AccountUpdateModel(new AccountNameVo('New')),
                accountId: $accountId,
                currentUserId: $admin->getId(),
            );
        } finally {
            self::assertSame('Old', $this->bed->accountRepository()->findById($accountId)?->name);
        }
    }

    public function testMemberCannotRename(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Old');
        $member = $this->bed->createUser(email: 'member@example.com');
        $this->bed->addAccountMember($accountId, $member->getId());

        $this->expectException(UnauthorizedAccountAccessException::class);

        $this->bed->get(AccountUpdateUseCase::class)->execute(
            new AccountUpdateModel(new AccountNameVo('New')),
            accountId: $accountId,
            currentUserId: $member->getId(),
        );
    }

    public function testThrowsWhenUserIsNotMember(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Old');
        $outsider = $this->bed->createUser(email: 'outsider@example.com');

        $this->expectException(AccountNotFoundException::class);

        $this->bed->get(AccountUpdateUseCase::class)->execute(
            new AccountUpdateModel(new AccountNameVo('New')),
            accountId: $accountId,
            currentUserId: $outsider->getId(),
        );
    }

    public function testThrowsWhenAccountIsMissingOrDeleted(): void
    {
        $user = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'Old');
        $account = $this->bed->accountRepository()->findById($accountId);
        self::assertNotNull($account);
        $this->bed->run(fn () => $this->bed->accountRepository()->softDelete($account));

        $this->expectException(AccountNotFoundException::class);

        $this->bed->get(AccountUpdateUseCase::class)->execute(
            new AccountUpdateModel(new AccountNameVo('New')),
            accountId: $accountId,
            currentUserId: $user->getId(),
        );
    }

    public function testThrowsWhenAccountIdIsUnknown(): void
    {
        $user = $this->bed->createUser(email: 'owner@example.com');

        $this->expectException(AccountNotFoundException::class);

        $this->bed->get(AccountUpdateUseCase::class)->execute(
            new AccountUpdateModel(new AccountNameVo('New')),
            accountId: UidUtils::nil(),
            currentUserId: $user->getId(),
        );
    }
}
