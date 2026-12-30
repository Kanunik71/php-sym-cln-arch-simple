<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Account\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\Account\AccountMemberNotFoundException;
use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\Account\AccountOwnerCannotBeRemovedException;
use App\Application\Exception\Account\UnauthorizedAccountAccessException;
use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Model\File\FileUploadModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\UseCase\Account\Action\AccountMemberRemoveUseCase;
use App\Application\UseCase\User\Action\UserLoginUseCase;
use App\Application\ValueObject\Common\EmailVo;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;
use App\Tests\Support\Trait\Tool\SqlQueryCaptureTrait;
use DateTimeImmutable;

final class AccountMemberRemoveUseCaseTest extends DatabaseTestCase
{
    use SqlQueryCaptureTrait;

    public function testRemovesAdminMember(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $adminActor = $this->bed->createUser(email: 'admin-actor@example.com');
        $adminTarget = $this->bed->createUser(email: 'admin-target@example.com');
        $this->bed->addAccountMember($accountId, $adminActor->getId(), AccountRoleEnum::Admin);
        $this->bed->addAccountMember($accountId, $adminTarget->getId(), AccountRoleEnum::Admin);
        $this->bed->run(function () use ($adminTarget, $accountId): void {
            $this->bed->userRepository()->updateLastAccountId($adminTarget->getId(), $accountId);
            $this->bed->notificationPreferenceRepository()->save(
                NotificationPreferencesModel::default($adminTarget->getId(), $accountId),
            );
        });

        $otherAccountId = $this->bed->createAccountFor($adminTarget->getId(), 'Other');
        $targetTokenHash = hash('sha256', 'target-token');
        $keptTokenHash = hash('sha256', 'kept-token');
        $upload = FileUploadModel::createPending(
            accountId: $accountId,
            ownerId: $adminTarget->getId(),
            originalName: 'photo.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: strlen(TestBed::minimalJpeg()),
            expiresAt: new DateTimeImmutable('+15 minutes'),
        );
        $this->bed->run(function () use ($adminTarget, $accountId, $otherAccountId, $targetTokenHash, $keptTokenHash, $upload): void {
            $this->bed->refreshTokenRepository()->save(RefreshTokenModel::create(
                userId: $adminTarget->getId(),
                accountId: $accountId,
                tokenHash: $targetTokenHash,
                familyId: UidUtils::generateString(),
                expiresAt: new DateTimeImmutable('+1 hour'),
            ));
            $this->bed->refreshTokenRepository()->save(RefreshTokenModel::create(
                userId: $adminTarget->getId(),
                accountId: $otherAccountId,
                tokenHash: $keptTokenHash,
                familyId: UidUtils::generateString(),
                expiresAt: new DateTimeImmutable('+1 hour'),
            ));
            $this->bed->fileUploadRepository()->save($upload);
        });

        $task = $this->bed->createTask(
            accountId: $accountId,
            ownerId: $adminTarget->getId(),
            name: 'Task owned by removed admin',
            users: [
                TaskUserModel::create($adminTarget->getId(), TaskUserStatusEnum::Initial),
                TaskUserModel::create($owner->getId(), TaskUserStatusEnum::Initial),
            ],
        );
        $asset = $this->bed->createAssetForTask(
            accountId: $accountId,
            taskId: $task->getId(),
            ownerId: $adminTarget->getId(),
            name: 'Laptop',
        );

        $this->bed->get(AccountMemberRemoveUseCase::class)->execute(
            accountId: $accountId,
            targetUserId: $adminTarget->getId(),
            currentUserId: $adminActor->getId(),
        );

        $this->bed->clear();

        self::assertNull($this->bed->accountRepository()->findActiveMembership($adminTarget->getId(), $accountId));
        self::assertNull($this->bed->findNotificationPreferences($adminTarget->getId(), $accountId));
        self::assertNull($this->bed->findUserById($adminTarget->getId())?->lastAccountId);
        self::assertNull($this->bed->refreshTokenRepository()->findByHash($targetTokenHash));
        self::assertNotNull($this->bed->refreshTokenRepository()->findByHash($keptTokenHash));
        self::assertNull($this->bed->fileUploadRepository()->findById($upload->id));

        self::assertNotNull($this->bed->findTaskById($task->getId(), $accountId));
        self::assertNotNull($this->bed->findAssetById($asset->id, $accountId));
        self::assertNotNull($this->bed->accountRepository()->findById($accountId));
    }

    public function testRemovesMemberInRowLockOrder(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $member = $this->bed->createUser(email: 'member@example.com');
        $this->bed->addAccountMember($accountId, $member->getId());
        $this->bed->createTask(
            accountId: $accountId,
            ownerId: $owner->getId(),
            name: 'Member task',
            users: [TaskUserModel::create($member->getId(), TaskUserStatusEnum::Initial)],
        );
        $this->bed->run(function () use ($member, $accountId): void {
            $this->bed->userRepository()->updateLastAccountId($member->getId(), $accountId);
            $this->bed->notificationPreferenceRepository()->save(
                NotificationPreferencesModel::default($member->getId(), $accountId),
            );
            $this->bed->refreshTokenRepository()->save(RefreshTokenModel::create(
                userId: $member->getId(),
                accountId: $accountId,
                tokenHash: hash('sha256', 'order-token'),
                familyId: UidUtils::generateString(),
                expiresAt: new DateTimeImmutable('+1 hour'),
            ));
            $this->bed->fileUploadRepository()->save(FileUploadModel::createPending(
                accountId: $accountId,
                ownerId: $member->getId(),
                originalName: 'photo.jpg',
                mimeType: 'image/jpeg',
                sizeBytes: strlen(TestBed::minimalJpeg()),
                expiresAt: new DateTimeImmutable('+15 minutes'),
            ));
        });

        $remove = $this->bed->get(AccountMemberRemoveUseCase::class);

        $statements = $this->captureSql(fn () => $remove->execute(
            accountId: $accountId,
            targetUserId: $member->getId(),
            currentUserId: $owner->getId(),
        ));

        $this->assertSqlOrder($statements, [
            'FOR UPDATE',
            'DELETE FROM refresh_tokens',
            'DELETE FROM user_notification_preferences',
            'DELETE FROM file_uploads',
            'DELETE FROM account_users',
            'DELETE FROM task_users',
            'UPDATE users',
        ]);
    }

    public function testRemovesMemberWithUppercaseAccountIdResetsLastAccountId(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $member = $this->bed->createUser(email: 'member@example.com');
        $this->bed->addAccountMember($accountId, $member->getId());
        $this->bed->run(fn () => $this->bed->userRepository()->updateLastAccountId($member->getId(), $accountId));

        $this->bed->get(AccountMemberRemoveUseCase::class)->execute(
            accountId: strtoupper($accountId),
            targetUserId: $member->getId(),
            currentUserId: $owner->getId(),
        );

        $this->bed->clear();
        self::assertNull($this->bed->accountRepository()->findActiveMembership($member->getId(), $accountId));
        self::assertNull($this->bed->findUserById($member->getId())?->lastAccountId);
    }

    public function testRemovesMemberWithUppercaseTargetUserIdResetsLastAccountId(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $member = $this->bed->createUser(email: 'member@example.com');
        $this->bed->addAccountMember($accountId, $member->getId());
        $this->bed->run(fn () => $this->bed->userRepository()->updateLastAccountId($member->getId(), $accountId));

        $this->bed->get(AccountMemberRemoveUseCase::class)->execute(
            accountId: $accountId,
            targetUserId: strtoupper($member->getId()),
            currentUserId: $owner->getId(),
        );

        $this->bed->clear();
        self::assertNull($this->bed->accountRepository()->findActiveMembership($member->getId(), $accountId));
        self::assertNull($this->bed->findUserById($member->getId())?->lastAccountId);
    }

    public function testAllowsAdminSelfRemoval(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $admin = $this->bed->createUser(email: 'admin@example.com', password: 'secret123');
        $this->bed->addAccountMember($accountId, $admin->getId(), AccountRoleEnum::Admin);
        $this->bed->run(function () use ($admin, $accountId): void {
            $this->bed->userRepository()->updateLastAccountId($admin->getId(), $accountId);
            $this->bed->notificationPreferenceRepository()->save(
                NotificationPreferencesModel::default($admin->getId(), $accountId),
            );
        });

        $this->bed->get(AccountMemberRemoveUseCase::class)->execute(
            accountId: $accountId,
            targetUserId: $admin->getId(),
            currentUserId: $admin->getId(),
        );

        $this->bed->clear();
        self::assertNull($this->bed->accountRepository()->findActiveMembership($admin->getId(), $accountId));
        self::assertNull($this->bed->findNotificationPreferences($admin->getId(), $accountId));
        $stored = $this->bed->findUserById($admin->getId());
        self::assertNotNull($stored);
        self::assertNull($stored->lastAccountId);

        $login = $this->bed->get(UserLoginUseCase::class)->execute(new UserLoginModel(
            email: new EmailVo('admin@example.com'),
            password: 'secret123',
        ));
        self::assertNull($login->accountId);
    }

    public function testOwnerCannotBeRemoved(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $admin = $this->bed->createUser(email: 'admin@example.com');
        $this->bed->addAccountMember($accountId, $admin->getId(), AccountRoleEnum::Admin);

        $this->expectException(AccountOwnerCannotBeRemovedException::class);

        try {
            $this->bed->get(AccountMemberRemoveUseCase::class)->execute(
                accountId: $accountId,
                targetUserId: $owner->getId(),
                currentUserId: $admin->getId(),
            );
        } finally {
            self::assertNotNull($this->bed->accountRepository()->findActiveMembership($owner->getId(), $accountId));
        }
    }

    public function testMemberCannotRemove(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $member = $this->bed->createUser(email: 'member@example.com');
        $target = $this->bed->createUser(email: 'target@example.com');
        $this->bed->addAccountMember($accountId, $member->getId());
        $this->bed->addAccountMember($accountId, $target->getId());

        $this->expectException(UnauthorizedAccountAccessException::class);

        $this->bed->get(AccountMemberRemoveUseCase::class)->execute(
            accountId: $accountId,
            targetUserId: $target->getId(),
            currentUserId: $member->getId(),
        );
    }

    public function testThrowsWhenTargetIsNotMember(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $outsider = $this->bed->createUser(email: 'outsider@example.com');

        $this->expectException(AccountMemberNotFoundException::class);

        $this->bed->get(AccountMemberRemoveUseCase::class)->execute(
            accountId: $accountId,
            targetUserId: $outsider->getId(),
            currentUserId: $owner->getId(),
        );
    }

    public function testThrowsWhenAccountIsForeign(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Team');
        $outsider = $this->bed->createUser(email: 'outsider@example.com');

        $this->expectException(AccountNotFoundException::class);

        $this->bed->get(AccountMemberRemoveUseCase::class)->execute(
            accountId: $accountId,
            targetUserId: $owner->getId(),
            currentUserId: $outsider->getId(),
        );
    }
}
