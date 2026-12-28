<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Account\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Exception\User\InvalidCredentialsException;
use App\Application\Model\Account\Action\AccountCreateModel;
use App\Application\UseCase\Account\Action\AccountCreateUseCase;
use App\Application\ValueObject\Account\AccountNameVo;
use App\Tests\DatabaseTestCase;

final class AccountCreateUseCaseTest extends DatabaseTestCase
{
    public function testCreatesAccountWithOwnerMembership(): void
    {
        $user = $this->bed->createUser(email: 'creator@example.com');

        $view = $this->bed->get(AccountCreateUseCase::class)->execute(
            new AccountCreateModel(new AccountNameVo('Demo')),
            $user->getId(),
        );

        self::assertSame('Demo', $view->name);
        self::assertSame($user->getId(), $view->ownerId);
        self::assertSame(AccountRoleEnum::Owner, $view->role);

        $this->bed->clear();
        $stored = $this->bed->accountRepository()->findById($view->id);
        self::assertNotNull($stored);
        self::assertSame('Demo', $stored->name);

        $membership = $this->bed->accountRepository()->findActiveMembership($user->getId(), $view->id);
        self::assertNotNull($membership);
        self::assertSame(AccountRoleEnum::Owner, $membership->role);

        $preferences = $this->bed->findNotificationPreferences($user->getId(), $view->id);
        self::assertNotNull($preferences);
        $storedPreference = $preferences->preferences[NotificationTypeEnum::UserUpdated->value];
        self::assertTrue($storedPreference->enabled);
        self::assertSame([NotificationChannelEnum::Email, NotificationChannelEnum::Sms], $storedPreference->channels);

        $storedUser = $this->bed->findUserById($user->getId());
        self::assertNotNull($storedUser);
        self::assertNull($storedUser->lastAccountId);
    }

    public function testAllowsAccountlessUser(): void
    {
        $user = $this->bed->createUser(email: 'accountless@example.com');

        $view = $this->bed->get(AccountCreateUseCase::class)->execute(
            new AccountCreateModel(new AccountNameVo('First')),
            $user->getId(),
        );

        self::assertSame(AccountRoleEnum::Owner, $view->role);

        $this->bed->clear();
        self::assertNotNull($this->bed->accountRepository()->findById($view->id));
        self::assertNull($this->bed->findUserById($user->getId())?->lastAccountId);
    }

    public function testRejectsSoftDeletedUser(): void
    {
        $user = $this->bed->createUser(email: 'deleted-creator@example.com');
        $this->bed->run(fn () => $this->bed->userRepository()->delete($user));

        $this->expectException(InvalidCredentialsException::class);

        $this->bed->get(AccountCreateUseCase::class)->execute(
            new AccountCreateModel(new AccountNameVo('Orphan')),
            $user->getId(),
        );
    }
}
