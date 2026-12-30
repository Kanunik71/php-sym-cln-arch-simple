<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Action;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\User\UnauthorizedUserAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Model\File\FileUploadModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\UseCase\User\Action\UserDeleteUseCase;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskUserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;
use App\Tests\Support\Trait\Tool\SqlQueryCaptureTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use RuntimeException;

final class UserDeleteUseCaseTest extends DatabaseTestCase
{
    use SqlQueryCaptureTrait;

    public function testSoftDeletesOwnAccount(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $deletedUserId = $user->getId();

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $deletedUserId,
            currentUserId: $deletedUserId,
            accountId: $accountId,
        );

        $this->bed->clear();
        self::assertNull($this->bed->findUserById($deletedUserId));
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $deletedAt = $connection->fetchOne(
            strtr('SELECT {deleted_at} FROM {table} WHERE {id} = :id', [
                '{table}' => UserEntity::TABLE,
                '{deleted_at}' => UserEntity::COLUMN_DELETED_AT,
                '{id}' => UserEntity::COLUMN_ID,
            ]),
            ['id' => DoctrineUuidUtils::toDatabaseValue($deletedUserId, $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );
        self::assertNotNull($deletedAt);
        self::assertNull($this->bed->accountRepository()->findById($accountId));
    }

    public function testDeletesOwnerOfSingleAccount(): void
    {
        $user = $this->bed->createUser(email: 'single-owner@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'Only');
        $userId = $user->getId();

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $userId,
            currentUserId: $userId,
            accountId: $accountId,
        );

        $this->bed->clear();
        self::assertNull($this->bed->findUserById($userId));
        self::assertNull($this->bed->accountRepository()->findById($accountId));
        self::assertNull($this->bed->accountRepository()->findActiveMembership($userId, $accountId));
        self::assertNull($this->bed->findNotificationPreferences($userId, $accountId));
    }

    public function testDeletesRefreshTokensAndKeepsOtherUsersTokens(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $other = $this->bed->createUser(email: 'other@example.com');
        $otherAccountId = $this->bed->createOwnedAccount($other);
        $refreshTokens = $this->bed->get(RefreshTokenService::class);
        $repository = $this->bed->refreshTokenRepository();

        $own = $this->bed->run(fn () => $refreshTokens->create($user->getId(), $accountId));
        $foreign = $this->bed->run(fn () => $refreshTokens->create($other->getId(), $otherAccountId));

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->bed->clear();

        $this->assertNull($repository->findByHash(RefreshTokenService::hash($own->token)));
        $this->assertNotNull($repository->findByHash(RefreshTokenService::hash($foreign->token)));
    }

    public function testKeepsSharedAccountDataWithDeletedOwner(): void
    {
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($owner);
        $user = $this->bed->createUser(email: 'john@example.com');
        $deletedUserId = $user->getId();
        $this->bed->addAccountMember($accountId, $deletedUserId);
        $this->setLastAccountId($deletedUserId, $accountId);
        $this->createPreferences($deletedUserId, $accountId);

        $task = $this->bed->createTask(
            accountId: $accountId,
            ownerId: $owner->getId(),
            name: 'Shared task',
            users: [
                TaskUserModel::create($deletedUserId, TaskUserStatusEnum::Initial),
                TaskUserModel::create($owner->getId(), TaskUserStatusEnum::Initial),
            ],
        );
        $asset = $this->bed->createAssetForTask(
            accountId: $accountId,
            taskId: $task->getId(),
            ownerId: $deletedUserId,
            name: 'Laptop',
            price: 999.99,
        );
        $assetId = $asset->id;
        $taskId = $task->getId();

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $deletedUserId,
            currentUserId: $deletedUserId,
            accountId: $accountId,
        );

        $this->bed->clear();

        $this->assertNull($this->bed->findUserById($deletedUserId));
        self::assertNotNull($this->bed->accountRepository()->findById($accountId));
        $this->assertNotNull($this->bed->findAssetById($assetId, $accountId));
        $this->assertNotNull($this->bed->findTaskById($taskId, $accountId));
        self::assertNull($this->bed->findNotificationPreferences($deletedUserId, $accountId));
        self::assertNull($this->bed->accountRepository()->findActiveMembership($deletedUserId, $accountId));
        self::assertNull($this->findTaskUser($taskId, $deletedUserId));
        self::assertNotNull($this->findTaskUser($taskId, $owner->getId()));
        self::assertNotNull($this->bed->findNotificationPreferences($owner->getId(), $accountId));
    }

    public function testMemberBecomesAccountlessAfterOwnerDeletion(): void
    {
        $user = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $member = $this->bed->createUser(email: 'member@example.com');
        $this->bed->addAccountMember($accountId, $member->getId());
        $this->setLastAccountId($member->getId(), $accountId);
        $this->createPreferences($member->getId(), $accountId);

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->bed->clear();

        self::assertNull($this->bed->accountRepository()->findById($accountId));
        self::assertNull($this->bed->accountRepository()->findActiveMembership($member->getId(), $accountId));
        $storedMember = $this->bed->findUserById($member->getId());
        self::assertNotNull($storedMember);
        self::assertNull($storedMember->lastAccountId);
        self::assertNull($this->bed->findNotificationPreferences($member->getId(), $accountId));
    }

    public function testClearsOwnAvatarOnSoftDeleteAndKeepsOtherUsersAvatar(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $other = $this->bed->createUser(email: 'other@example.com');
        $ownAvatar = $this->bed->uploadGlobalTmpImage($user->getId());
        $otherAvatar = $this->bed->uploadGlobalTmpImage($other->getId());
        $this->setAvatarFileId($user->getId(), $ownAvatar->id);
        $this->setAvatarFileId($other->getId(), $otherAvatar->id);
        $this->bed->clear();
        $deletedUserId = $user->getId();

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $deletedUserId,
            currentUserId: $deletedUserId,
            accountId: $accountId,
        );

        $this->bed->clear();
        self::assertNull($this->avatarFileIdInDb($deletedUserId));
        self::assertSame($otherAvatar->id, $this->avatarFileIdInDb($other->getId()));
    }

    public function testRollsBackWhenDeleteFails(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $userId = $user->getId();
        $refreshTokens = $this->bed->get(RefreshTokenService::class);
        $created = $this->bed->run(fn () => $refreshTokens->create($userId, $accountId));
        $repository = $this->bed->refreshTokenRepository();

        $entityManager = $this->bed->get(EntityManagerInterface::class);
        $entityManager->getEventManager()->addEventListener(Events::postFlush, new class {
            public function postFlush(PostFlushEventArgs $args): void
            {
                throw new RuntimeException('forced rollback');
            }
        });

        try {
            $this->bed->get(UserDeleteUseCase::class)->execute(
                userId: $userId,
                currentUserId: $userId,
                accountId: $accountId,
            );
            $this->fail('Delete must fail so the transaction can roll back.');
        } catch (RuntimeException $exception) {
            $this->assertSame('forced rollback', $exception->getMessage());
        }

        self::ensureKernelShutdown();
        self::bootKernel();
        $this->bed = TestBed::create(static::getContainer());

        $this->assertNotNull($this->bed->findUserById($userId));
        $this->assertNotNull($this->bed->accountRepository()->findById($accountId));
        $this->assertNotNull($repository->findByHash(RefreshTokenService::hash($created->token)));
    }

    public function testThrowsWhenUserNotFound(): void
    {
        $deleteUser = $this->bed->get(UserDeleteUseCase::class);

        $this->expectException(UserNotFoundException::class);

        $deleteUser->execute(
            userId: UidUtils::nil(),
            currentUserId: UidUtils::nil(),
            accountId: UidUtils::generateString(),
        );
    }

    public function testThrowsWhenDeletingAnotherUser(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $other = $this->bed->createUser(email: 'other@example.com');

        $deleteUser = $this->bed->get(UserDeleteUseCase::class);

        $this->expectException(UnauthorizedUserAccessException::class);

        $deleteUser->execute(
            userId: $user->getId(),
            currentUserId: $other->getId(),
            accountId: UidUtils::generateString(),
        );
    }

    public function testDeniesForeignUserBeforeCheckingExistence(): void
    {
        $deleteUser = $this->bed->get(UserDeleteUseCase::class);

        $this->expectException(UnauthorizedUserAccessException::class);

        $deleteUser->execute(
            userId: UidUtils::nil(),
            currentUserId: UidUtils::generateString(),
            accountId: UidUtils::generateString(),
        );
    }

    public function testDeletesInRowLockOrder(): void
    {
        $user = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'Owned');
        $member = $this->bed->createUser(email: 'member@example.com');
        $this->bed->addAccountMember($accountId, $member->getId());
        $this->setLastAccountId($member->getId(), $accountId);
        $this->createPreferences($member->getId(), $accountId);
        $this->bed->createTask(
            accountId: $accountId,
            ownerId: $member->getId(),
            name: 'Member task',
            users: [TaskUserModel::create($user->getId(), TaskUserStatusEnum::Active)],
        );
        $avatar = $this->bed->uploadGlobalTmpImage($user->getId());
        $this->setAvatarFileId($user->getId(), $avatar->id);
        $this->bed->run(function () use ($user, $accountId): void {
            $this->bed->get(RefreshTokenService::class)->create($user->getId(), $accountId);
            $this->bed->fileUploadRepository()->save(FileUploadModel::createPending(
                accountId: $accountId,
                ownerId: $user->getId(),
                originalName: 'photo.jpg',
                mimeType: 'image/jpeg',
                sizeBytes: strlen(TestBed::minimalJpeg()),
                expiresAt: new DateTimeImmutable('+15 minutes'),
            ));
        });
        $this->bed->clear();
        $userId = $user->getId();

        $delete = $this->bed->get(UserDeleteUseCase::class);

        $statements = $this->captureSql(fn () => $delete->execute(
            userId: $userId,
            currentUserId: $userId,
            accountId: $accountId,
        ));

        $this->assertSqlOrder($statements, [
            'FOR UPDATE',
            'FROM accounts',
            'UPDATE users SET last_account_id',
            'UPDATE users SET avatar_file_id',
            'DELETE FROM refresh_tokens',
            'DELETE FROM user_notification_preferences',
            'DELETE FROM file_uploads',
            'UPDATE accounts',
            'DELETE FROM account_users',
            'DELETE FROM task_users',
            'UPDATE users SET deleted_at',
        ]);
    }

    private function createPreferences(string $userId, string $accountId): void
    {
        $this->bed->run(fn (): NotificationPreferencesModel => $this->bed->notificationPreferenceRepository()->save(
            NotificationPreferencesModel::default($userId, $accountId),
        ));
    }

    private function setLastAccountId(string $userId, string $accountId): void
    {
        $this->bed->run(function () use ($userId, $accountId): void {
            $this->bed->userRepository()->updateLastAccountId($userId, $accountId);
        });
    }

    private function findTaskUser(string $taskId, string $userId): mixed
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();

        $value = $connection->fetchOne(
            strtr(
                'SELECT {id} FROM {table} WHERE {task_id} = :taskId AND {user_id} = :userId',
                [
                    '{table}' => TaskUserEntity::TABLE,
                    '{id}' => TaskUserEntity::COLUMN_ID,
                    '{task_id}' => TaskUserEntity::COLUMN_TASK_ID,
                    '{user_id}' => TaskUserEntity::COLUMN_USER_ID,
                ],
            ),
            [
                'taskId' => DoctrineUuidUtils::toDatabaseValue($taskId, $platform),
                'userId' => DoctrineUuidUtils::toDatabaseValue($userId, $platform),
            ],
            [
                'taskId' => DoctrineUuidUtils::bindingType(),
                'userId' => DoctrineUuidUtils::bindingType(),
            ],
        );

        return $value === false ? null : $value;
    }

    private function setAvatarFileId(string $userId, string $fileId): void
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $connection->executeStatement(
            strtr(
                'UPDATE {table} SET {avatar_file_id} = :fileId WHERE {id} = :userId',
                [
                    '{table}' => UserEntity::TABLE,
                    '{avatar_file_id}' => UserEntity::COLUMN_AVATAR_FILE_ID,
                    '{id}' => UserEntity::COLUMN_ID,
                ],
            ),
            [
                'fileId' => DoctrineUuidUtils::toDatabaseValue($fileId, $platform),
                'userId' => DoctrineUuidUtils::toDatabaseValue($userId, $platform),
            ],
            [
                'fileId' => DoctrineUuidUtils::bindingType(),
                'userId' => DoctrineUuidUtils::bindingType(),
            ],
        );
    }

    private function avatarFileIdInDb(string $userId): ?string
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $row = $connection->fetchAssociative(
            strtr(
                'SELECT {avatar_file_id} FROM {table} WHERE {id} = :userId',
                [
                    '{table}' => UserEntity::TABLE,
                    '{avatar_file_id}' => UserEntity::COLUMN_AVATAR_FILE_ID,
                    '{id}' => UserEntity::COLUMN_ID,
                ],
            ),
            ['userId' => DoctrineUuidUtils::toDatabaseValue($userId, $platform)],
            ['userId' => DoctrineUuidUtils::bindingType()],
        );
        self::assertIsArray($row);
        $value = $row[UserEntity::COLUMN_AVATAR_FILE_ID] ?? null;

        return $value !== null ? DoctrineUuidUtils::binaryToString($value, $platform) : null;
    }
}
