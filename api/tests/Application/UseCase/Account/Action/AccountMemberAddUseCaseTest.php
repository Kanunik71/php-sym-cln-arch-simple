<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Account\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Exception\Account\AccountMemberAlreadyExistsException;
use App\Application\Exception\Account\UnauthorizedAccountAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Model\Account\Action\AccountMemberAddModel;
use App\Application\UseCase\Account\Action\AccountMemberAddUseCase;
use App\Application\ValueObject\Common\EmailVo;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Tool\SqlQueryCaptureTrait;

final class AccountMemberAddUseCaseTest extends DatabaseTestCase
{
    use SqlQueryCaptureTrait;

    public function testAddsMemberByEmail(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $target = $this->bed->createUser(email: 'target@example.com');

        $view = $this->bed->get(AccountMemberAddUseCase::class)->execute(
            new AccountMemberAddModel(new EmailVo('target@example.com'), AccountRoleEnum::Admin),
            accountId: $accountId,
            currentUserId: $owner->getId(),
        );

        self::assertSame($target->getId(), $view->userId);
        self::assertSame('target@example.com', $view->email);
        self::assertSame(AccountRoleEnum::Admin, $view->role);

        $this->bed->clear();
        $membership = $this->bed->accountRepository()->findActiveMembership($target->getId(), $accountId);
        self::assertNotNull($membership);
        self::assertSame(AccountRoleEnum::Admin, $membership->role);
    }

    public function testLocksUserBeforeInsertingMembershipAndPreferences(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $this->bed->createUser(email: 'target@example.com');

        $add = $this->bed->get(AccountMemberAddUseCase::class);

        $statements = $this->captureSql(fn () => $add->execute(
            new AccountMemberAddModel(new EmailVo('target@example.com')),
            accountId: $accountId,
            currentUserId: $owner->getId(),
        ));

        $this->assertSqlOrder($statements, [
            'FOR UPDATE',
            'INSERT INTO account_users',
            'INSERT INTO user_notification_preferences',
        ]);
    }

    public function testCreatesDefaultPreferences(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $target = $this->bed->createUser(email: 'target@example.com');

        $this->bed->get(AccountMemberAddUseCase::class)->execute(
            new AccountMemberAddModel(new EmailVo('target@example.com')),
            accountId: $accountId,
            currentUserId: $owner->getId(),
        );

        $this->bed->clear();
        $preferences = $this->bed->findNotificationPreferences($target->getId(), $accountId);
        self::assertNotNull($preferences);
        $stored = $preferences->preferences[NotificationTypeEnum::UserUpdated->value];
        self::assertTrue($stored->enabled);
        self::assertSame([NotificationChannelEnum::Email, NotificationChannelEnum::Sms], $stored->channels);
    }

    public function testAdminCanAddMember(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $admin = $this->bed->createUser(email: 'admin@example.com');
        $this->bed->addAccountMember($accountId, $admin->getId(), AccountRoleEnum::Admin);
        $target = $this->bed->createUser(email: 'target@example.com');

        $view = $this->bed->get(AccountMemberAddUseCase::class)->execute(
            new AccountMemberAddModel(new EmailVo('target@example.com')),
            accountId: $accountId,
            currentUserId: $admin->getId(),
        );

        self::assertSame($target->getId(), $view->userId);
        self::assertSame(AccountRoleEnum::Member, $view->role);
    }

    public function testThrowsWhenMemberAlreadyExists(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');

        $this->expectException(AccountMemberAlreadyExistsException::class);

        $this->bed->get(AccountMemberAddUseCase::class)->execute(
            new AccountMemberAddModel(new EmailVo('owner@example.com')),
            accountId: $accountId,
            currentUserId: $owner->getId(),
        );
    }

    public function testThrowsWhenTargetUserMissing(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');

        $this->expectException(UserNotFoundException::class);

        $this->bed->get(AccountMemberAddUseCase::class)->execute(
            new AccountMemberAddModel(new EmailVo('missing@example.com')),
            accountId: $accountId,
            currentUserId: $owner->getId(),
        );
    }

    public function testMemberCannotAddMember(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $member = $this->bed->createUser(email: 'member@example.com');
        $this->bed->addAccountMember($accountId, $member->getId());
        $this->bed->createUser(email: 'target@example.com');

        $this->expectException(UnauthorizedAccountAccessException::class);

        $this->bed->get(AccountMemberAddUseCase::class)->execute(
            new AccountMemberAddModel(new EmailVo('target@example.com')),
            accountId: $accountId,
            currentUserId: $member->getId(),
        );
    }
}
