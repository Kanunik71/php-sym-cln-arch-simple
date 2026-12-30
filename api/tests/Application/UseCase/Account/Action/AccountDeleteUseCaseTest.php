<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Account\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\Account\UnauthorizedAccountAccessException;
use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Model\File\FileUploadModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\UseCase\Account\Action\AccountDeleteUseCase;
use App\Application\UseCase\User\Action\UserLoginUseCase;
use App\Application\ValueObject\Common\EmailVo;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;
use App\Tests\Support\Trait\Tool\SqlQueryCaptureTrait;
use DateTimeImmutable;

final class AccountDeleteUseCaseTest extends DatabaseTestCase
{
    use SqlQueryCaptureTrait;

    public function testSoftDeletesAccountAndRevokesAccess(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Shared');
        $member = $this->bed->createUser(email: 'member@example.com');
        $this->bed->addAccountMember($accountId, $member->getId(), AccountRoleEnum::Admin);
        $this->bed->run(fn () => $this->bed->userRepository()->updateLastAccountId($member->getId(), $accountId));

        $refreshTokenHash = hash('sha256', 'member-refresh-token');
        $upload = FileUploadModel::createPending(
            accountId: $accountId,
            ownerId: $member->getId(),
            originalName: 'photo.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: strlen(TestBed::minimalJpeg()),
            expiresAt: new DateTimeImmutable('+15 minutes'),
        );
        $this->bed->run(function () use ($member, $accountId, $refreshTokenHash, $upload): void {
            $this->bed->notificationPreferenceRepository()->save(
                NotificationPreferencesModel::default($member->getId(), $accountId),
            );
            $this->bed->refreshTokenRepository()->save(RefreshTokenModel::create(
                userId: $member->getId(),
                accountId: $accountId,
                tokenHash: $refreshTokenHash,
                familyId: UidUtils::generateString(),
                expiresAt: new DateTimeImmutable('+1 hour'),
            ));
            $this->bed->fileUploadRepository()->save($upload);
        });

        $globalAvatar = $this->bed->uploadGlobalTmpImage($owner->getId());
        $currentOwner = $this->bed->findUserById($owner->getId());
        self::assertNotNull($currentOwner);
        $this->bed->run(fn () => $this->bed->userRepository()->update(
            $currentOwner->withProfile(
                fname: $currentOwner->getFname(),
                lname: $currentOwner->getLname(),
                email: $currentOwner->getEmail(),
                passwordHash: $currentOwner->getPasswordHash(),
                city: $currentOwner->getCity(),
                avatarFileId: $globalAvatar->id,
                phone: $currentOwner->getPhone(),
            ),
        ));
        self::assertSame($globalAvatar->id, $this->bed->findUserById($owner->getId())?->avatarFileId);

        $this->bed->get(AccountDeleteUseCase::class)->execute(
            accountId: $accountId,
            currentUserId: $owner->getId(),
        );

        $this->bed->clear();

        self::assertNull($this->bed->accountRepository()->findById($accountId));
        self::assertNull($this->bed->accountRepository()->findActiveMembership($owner->getId(), $accountId));
        self::assertNull($this->bed->accountRepository()->findActiveMembership($member->getId(), $accountId));
        self::assertNull($this->bed->findNotificationPreferences($member->getId(), $accountId));
        self::assertNull($this->bed->refreshTokenRepository()->findByHash($refreshTokenHash));
        self::assertNull($this->bed->fileUploadRepository()->findById($upload->id));
        self::assertNull($this->bed->findUserById($owner->getId())?->lastAccountId);
        self::assertNull($this->bed->findUserById($member->getId())?->lastAccountId);
        self::assertNotNull($this->bed->findUserById($member->getId()));

        $storedAvatar = $this->bed->findFileById($globalAvatar->id);
        self::assertNotNull($storedAvatar);
        self::assertSame($globalAvatar->id, $this->bed->findUserById($owner->getId())?->avatarFileId);
    }

    public function testDeletesInRowLockOrder(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Shared');
        $member = $this->bed->createUser(email: 'member@example.com');
        $this->bed->addAccountMember($accountId, $member->getId(), AccountRoleEnum::Admin);
        $upload = FileUploadModel::createPending(
            accountId: $accountId,
            ownerId: $member->getId(),
            originalName: 'photo.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: strlen(TestBed::minimalJpeg()),
            expiresAt: new DateTimeImmutable('+15 minutes'),
        );
        $this->bed->run(function () use ($member, $accountId, $upload): void {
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
            $this->bed->fileUploadRepository()->save($upload);
        });

        $delete = $this->bed->get(AccountDeleteUseCase::class);

        $statements = $this->captureSql(fn () => $delete->execute(
            accountId: $accountId,
            currentUserId: $owner->getId(),
        ));

        $this->assertSqlOrder($statements, [
            'UPDATE users',
            'DELETE FROM refresh_tokens',
            'DELETE FROM user_notification_preferences',
            'DELETE FROM file_uploads',
            'UPDATE accounts',
            'DELETE FROM account_users',
        ]);
    }

    public function testDeletesLastAccountLeavingUserAccountless(): void
    {
        $owner = $this->bed->createUser(email: 'only@example.com', password: 'secret123');
        $accountId = $this->bed->createOwnedAccount($owner, 'Only');

        $this->bed->get(AccountDeleteUseCase::class)->execute(
            accountId: $accountId,
            currentUserId: $owner->getId(),
        );

        $this->bed->clear();
        $stored = $this->bed->findUserById($owner->getId());
        self::assertNotNull($stored);
        self::assertNull($stored->lastAccountId);
        self::assertNull($this->bed->accountRepository()->findById($accountId));

        $login = $this->bed->get(UserLoginUseCase::class)->execute(new UserLoginModel(
            email: new EmailVo('only@example.com'),
            password: 'secret123',
        ));
        self::assertNull($login->accountId);
        self::assertNotSame('', $login->token);
    }

    public function testAdminCannotDelete(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Account');
        $admin = $this->bed->createUser(email: 'admin@example.com');
        $this->bed->addAccountMember($accountId, $admin->getId(), AccountRoleEnum::Admin);

        $this->expectException(UnauthorizedAccountAccessException::class);

        try {
            $this->bed->get(AccountDeleteUseCase::class)->execute(
                accountId: $accountId,
                currentUserId: $admin->getId(),
            );
        } finally {
            self::assertNotNull($this->bed->accountRepository()->findById($accountId));
        }
    }

    public function testThrowsWhenAccountIsForeign(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Account');
        $outsider = $this->bed->createUser(email: 'outsider@example.com');

        $this->expectException(AccountNotFoundException::class);

        $this->bed->get(AccountDeleteUseCase::class)->execute(
            accountId: $accountId,
            currentUserId: $outsider->getId(),
        );
    }

    public function testThrowsWhenAlreadyDeleted(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner, 'Account');
        $delete = $this->bed->get(AccountDeleteUseCase::class);
        $delete->execute(accountId: $accountId, currentUserId: $owner->getId());

        $this->expectException(AccountNotFoundException::class);

        $delete->execute(accountId: $accountId, currentUserId: $owner->getId());
    }
}
