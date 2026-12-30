<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Integrity\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Enum\TaskGroup\TaskGroupStatusEnum;
use App\Application\Event\File\FileDetachedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\File\FileModel;
use App\Application\Model\File\FileUploadModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Model\Task\TaskModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Model\User\UserModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\UseCase\Integrity\Action\OrphanCleanupUseCase;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Common\DatabaseRawSqlTrait;
use DateTimeImmutable;

final class OrphanCleanupUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;
    use DatabaseRawSqlTrait;

    public function testRepairsOrphanLinksAndReferencesWithSideEffects(): void
    {
        $owner = $this->createUser('owner@example.com');
        $account = $this->createAccount($owner->getId());
        $accountId = $account->id;
        $task = $this->createTask($accountId, $owner->getId(), 'Existing task');
        $group = $this->createTaskGroup($accountId, $owner->getId(), 'Existing group');
        $this->bed->run(fn () => $this->bed->taskGroupTaskLink()->attach($group->id, $task->id));
        $file = $this->createFile($accountId, $owner->getId());
        $asset = $this->createAsset($accountId, $owner->getId());
        $this->bed->run(fn () => $this->bed->assetTaskLink()->attach($asset->id, $task->id));
        $this->bed->run(fn () => $this->bed->assetImageLink()->replaceFiles($asset->id, [$file->id]));
        $child = $this->createTask($accountId, $owner->getId(), 'Child task');
        $missingId = UidUtils::generateString();

        $this->insertRawAssetTask($missingId, $task->id);
        $this->insertRawAssetTask($asset->id, $missingId);
        $this->insertRawTaskGroupTask($group->id, $missingId);
        $this->insertRawAssetFile($missingId, $file->id);
        $this->insertRawTaskUser($task->id, $missingId);
        $this->insertRawTaskUser($missingId, $owner->getId());
        $this->insertRawAccountUser($accountId, $missingId);

        $this->rawExec(
            'UPDATE tasks SET parent_id = CAST(:missing AS uuid) WHERE id = CAST(:id AS uuid)',
            ['missing' => $missingId, 'id' => $child->id],
        );
        $this->rawExec(
            'UPDATE users SET avatar_file_id = CAST(:missing AS uuid) WHERE id = CAST(:id AS uuid)',
            ['missing' => $missingId, 'id' => $owner->getId()],
        );

        $this->insertRawRefreshToken($missingId);
        $this->savePreferencesFor($missingId, $accountId);

        $storage = $this->bed->get(FileStorageInterface::class);
        $pendingUpload = $this->createUpload($accountId, $missingId, FileUploadStatusEnum::Pending);
        $completedUpload = $this->createUpload($accountId, $missingId, FileUploadStatusEnum::Completed);
        $pendingStagingKey = $pendingUpload->stagingKey;
        $completedStagingKey = $completedUpload->stagingKey;
        $storage->write($pendingStagingKey, 'x');
        $storage->write(FileModel::storageKey($pendingUpload->id), 'x');
        $storage->write($completedStagingKey, 'x');
        $storage->write(FileModel::storageKey($completedUpload->id), 'x');

        $this->bed->clear();

        $useCase = $this->bed->get(OrphanCleanupUseCase::class);
        $result = $useCase->execute();

        self::assertGreaterThan(0, $result->repaired);
        $this->bed->clear();

        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM asset_task WHERE asset_id = CAST(:id AS uuid) OR task_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM task_group_task WHERE task_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM asset_file WHERE asset_id = CAST(:id AS uuid) OR file_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM task_users WHERE task_id = CAST(:id AS uuid) OR user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM refresh_tokens WHERE user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM user_notification_preferences WHERE user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM account_users WHERE user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM file_uploads WHERE id = CAST(:id AS uuid)',
            ['id' => $pendingUpload->id],
        ));
        self::assertSame(1, $this->rawCount(
            'SELECT COUNT(*) FROM file_uploads WHERE id = CAST(:id AS uuid)',
            ['id' => $completedUpload->id],
        ));

        $childAfter = $this->bed->taskRepository()->findById($child->id, $accountId);
        self::assertNotNull($childAfter);
        self::assertNull($childAfter->parentId);

        $ownerAfter = $this->bed->userRepository()->findById($owner->getId());
        self::assertNotNull($ownerAfter);
        self::assertNull($ownerAfter->avatarFileId);

        self::assertNotNull($this->bed->assetRepository()->findById($asset->id, $accountId));

        $this->bed->relayOutbox();

        $this->assertDispatched(
            FileDetachedEvent::class,
            predicate: static fn (FileDetachedEvent $event): bool => $event->fileId === $file->id,
            resetTransport: false,
        );
        $this->assertDispatched(
            TaskGroupRecalculationByGroupIdsRequestedEvent::class,
            predicate: static fn (TaskGroupRecalculationByGroupIdsRequestedEvent $event): bool => $event->accountId === $accountId
                && in_array($group->id, $event->taskGroupIds, true),
        );

        self::assertFalse($storage->exists($pendingStagingKey));
        self::assertFalse($storage->exists(FileModel::storageKey($pendingUpload->id)));
        self::assertTrue($storage->exists($completedStagingKey));
        self::assertTrue($storage->exists(FileModel::storageKey($completedUpload->id)));

        $second = $useCase->execute();
        self::assertSame(0, $second->repaired);
    }

    public function testClearsAvatarPointingToSoftDeletedFile(): void
    {
        $owner = $this->createUser('owner@example.com');
        $account = $this->createAccount($owner->getId());
        $file = $this->createFile($account->id, $owner->getId());

        $this->rawExec(
            'UPDATE users SET avatar_file_id = CAST(:fileId AS uuid) WHERE id = CAST(:userId AS uuid)',
            ['fileId' => $file->id, 'userId' => $owner->getId()],
        );
        $this->bed->run(fn () => $this->bed->fileRepository()->delete($file));
        $this->bed->clear();

        $result = $this->bed->get(OrphanCleanupUseCase::class)->execute();

        self::assertGreaterThan(0, $result->repaired);
        $this->bed->clear();
        $after = $this->bed->userRepository()->findById($owner->getId());
        self::assertNotNull($after);
        self::assertNull($after->avatarFileId);
    }

    public function testKeepsOwnedAggregatesOfMissingUserAndCleansTechnicalRows(): void
    {
        $missing = $this->createUser('missing-owner@example.com');
        $missingId = $missing->getId();
        $other = $this->createUser('alive-owner@example.com');
        $account = $this->createAccount($other->getId());
        $accountId = $account->id;
        $this->addMember($accountId, $missingId);

        $ownedTask = $this->createTask($accountId, $missingId, 'Owned task', [
            TaskUserModel::create($missingId, TaskUserStatusEnum::Active),
            TaskUserModel::create($other->getId(), TaskUserStatusEnum::Active),
        ]);
        $sharedTask = $this->createTask($accountId, $other->getId(), 'Shared task', [
            TaskUserModel::create($missingId, TaskUserStatusEnum::Active),
            TaskUserModel::create($other->getId(), TaskUserStatusEnum::Active),
        ]);
        $file = $this->createFile($accountId, $missingId);
        $asset = $this->createAsset($accountId, $missingId);
        $this->bed->run(fn () => $this->bed->assetTaskLink()->attach($asset->id, $ownedTask->id));
        $group = $this->createTaskGroup($accountId, $missingId, 'Owned group');
        $this->savePreferencesFor($missingId, $accountId);
        $this->insertRawRefreshToken($missingId);

        $storage = $this->bed->get(FileStorageInterface::class);
        $upload = $this->createUpload($accountId, $missingId, FileUploadStatusEnum::Pending);
        $storage->write($upload->stagingKey, 'x');
        $storage->write(FileModel::storageKey($upload->id), 'x');

        $this->rawExec(
            'DELETE FROM users WHERE id = CAST(:id AS uuid)',
            ['id' => $missingId],
        );

        $this->bed->clear();

        $useCase = $this->bed->get(OrphanCleanupUseCase::class);
        $result = $useCase->execute();

        self::assertGreaterThan(0, $result->repaired);
        $this->bed->clear();

        self::assertNull($this->bed->userRepository()->findById($missingId));
        self::assertNotNull($this->bed->taskRepository()->findById($ownedTask->id, $accountId));
        self::assertNotNull($this->bed->taskRepository()->findById($sharedTask->id, $accountId));
        self::assertNotNull($this->bed->assetRepository()->findById($asset->id, $accountId));
        self::assertNotNull($this->bed->fileRepository()->findById($file->id));
        self::assertNotNull($this->bed->taskGroupRepository()->findById($group->id, $accountId));
        self::assertNull($this->bed->notificationPreferenceRepository()->findByOwnerId($missingId, $accountId));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM refresh_tokens WHERE user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM file_uploads WHERE id = CAST(:id AS uuid)',
            ['id' => $upload->id],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM task_users WHERE user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM account_users WHERE user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));

        $remainingUsers = $this->bed->taskRepository()->listUsers($sharedTask->id);
        self::assertCount(1, $remainingUsers);
        self::assertSame($other->getId(), $remainingUsers[0]->userId);

        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($upload->stagingKey));
        self::assertFalse($storage->exists(FileModel::storageKey($upload->id)));

        self::assertSame(0, $useCase->execute()->repaired);
    }

    public function testCleansTechnicalRowsOfMissingAccount(): void
    {
        $owner = $this->createUser('owner@example.com');
        $account = $this->createAccount($owner->getId());
        $activeAccountId = $account->id;
        $missingAccountId = UidUtils::generateString();

        $this->addMember($missingAccountId, $owner->getId());
        $this->savePreferencesFor($owner->getId(), $missingAccountId);
        $this->savePreferencesFor($owner->getId(), $activeAccountId);

        $storage = $this->bed->get(FileStorageInterface::class);
        $upload = $this->createUpload($missingAccountId, $owner->getId(), FileUploadStatusEnum::Pending);
        $storage->write($upload->stagingKey, 'x');
        $storage->write(FileModel::storageKey($upload->id), 'x');
        $activeUpload = $this->createUpload($activeAccountId, $owner->getId(), FileUploadStatusEnum::Pending);

        $this->bed->clear();

        $useCase = $this->bed->get(OrphanCleanupUseCase::class);
        $result = $useCase->execute();

        self::assertGreaterThan(0, $result->repaired);
        $this->bed->clear();

        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM account_users WHERE account_id = CAST(:id AS uuid)',
            ['id' => $missingAccountId],
        ));
        self::assertNull(
            $this->bed->notificationPreferenceRepository()->findByOwnerId($owner->getId(), $missingAccountId),
        );
        self::assertNotNull(
            $this->bed->notificationPreferenceRepository()->findByOwnerId($owner->getId(), $activeAccountId),
        );
        self::assertNull($this->bed->fileUploadRepository()->findById($upload->id));
        self::assertNotNull($this->bed->fileUploadRepository()->findById($activeUpload->id));

        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($upload->stagingKey));
        self::assertFalse($storage->exists(FileModel::storageKey($upload->id)));

        self::assertSame(0, $useCase->execute()->repaired);
    }

    private function createUser(string $email): UserModel
    {
        $now = new DateTimeImmutable();

        return $this->bed->run(fn (): UserModel => $this->bed->userRepository()->save(new UserModel(
            id: UidUtils::generateString(),
            fname: null,
            lname: null,
            email: new EmailVo($email),
            passwordHash: 'hash',
            createdAt: $now,
            updatedAt: $now,
        )));
    }

    private function createAccount(string $ownerId): AccountModel
    {
        $accounts = $this->bed->accountRepository();
        $account = $this->bed->run(
            fn (): AccountModel => $accounts->save(AccountModel::create('Account', $ownerId)),
        );
        $this->addMember($account->id, $ownerId, AccountRoleEnum::Owner);

        return $account;
    }

    private function addMember(
        string $accountId,
        string $userId,
        AccountRoleEnum $role = AccountRoleEnum::Member,
    ): void {
        $accounts = $this->bed->accountRepository();
        $this->bed->run(
            fn (): AccountMemberModel => $accounts->addMember(
                AccountMemberModel::create($accountId, $userId, $role),
            ),
        );
    }

    /**
     * @param list<TaskUserModel> $users
     */
    private function createTask(
        string $accountId,
        string $ownerId,
        string $name,
        array $users = [],
    ): TaskModel {
        $now = new DateTimeImmutable();

        return $this->bed->run(fn (): TaskModel => $this->bed->taskRepository()->save(
            new TaskModel(
                id: UidUtils::generateString(),
                accountId: $accountId,
                ownerId: $ownerId,
                name: $name,
                parentId: null,
                estimateTime: null,
                status: TaskStatusEnum::Initial,
                createdAt: $now,
                updatedAt: $now,
            ),
            users: $users,
        ));
    }

    private function createTaskGroup(string $accountId, string $ownerId, string $name): TaskGroupModel
    {
        return $this->bed->run(fn (): TaskGroupModel => $this->bed->taskGroupRepository()->save(
            new TaskGroupModel(
                id: UidUtils::generateString(),
                accountId: $accountId,
                ownerId: $ownerId,
                name: $name,
                status: TaskGroupStatusEnum::Initial,
                createdAt: new DateTimeImmutable(),
            ),
        ));
    }

    private function createAsset(string $accountId, string $ownerId): AssetModel
    {
        $now = new DateTimeImmutable();

        return $this->bed->run(fn (): AssetModel => $this->bed->assetRepository()->save(
            new AssetModel(
                id: UidUtils::generateString(),
                accountId: $accountId,
                name: 'Asset',
                price: new MoneyVo(100.0),
                type: AssetTypeEnum::Physical,
                ownerId: $ownerId,
                createdAt: $now,
                updatedAt: $now,
            ),
        ));
    }

    private function createFile(string $accountId, string $ownerId): FileModel
    {
        return $this->bed->run(fn (): FileModel => $this->bed->fileRepository()->save(
            FileModel::create(
                ownerId: $ownerId,
                originalName: 'file.jpg',
                mimeType: 'image/jpeg',
                sizeBytes: 1,
            ),
        ));
    }

    private function createUpload(
        string $accountId,
        string $ownerId,
        FileUploadStatusEnum $status,
    ): FileUploadModel {
        $upload = FileUploadModel::createPending(
            accountId: $accountId,
            ownerId: $ownerId,
            originalName: 'file.jpg',
            mimeType: 'image/jpeg',
            sizeBytes: 1,
            expiresAt: new DateTimeImmutable('+1 hour'),
        );
        if ($status !== FileUploadStatusEnum::Pending) {
            $upload = $upload->withStatus($status);
        }

        return $this->bed->run(
            fn (): FileUploadModel => $this->bed->fileUploadRepository()->save($upload),
        );
    }

    private function savePreferencesFor(string $userId, string $accountId): void
    {
        $repository = $this->bed->notificationPreferenceRepository();
        $this->bed->run(
            fn (): NotificationPreferencesModel => $repository->save(
                NotificationPreferencesModel::default($userId, $accountId),
            ),
        );
    }

    private function insertRawAssetTask(string $assetId, string $taskId): void
    {
        $this->rawExec(
            'INSERT INTO asset_task (asset_id, task_id) VALUES (CAST(:assetId AS uuid), CAST(:taskId AS uuid))',
            ['assetId' => $assetId, 'taskId' => $taskId],
        );
    }

    private function insertRawTaskGroupTask(string $groupId, string $taskId): void
    {
        $this->rawExec(
            'INSERT INTO task_group_task (task_group_id, task_id) VALUES (CAST(:groupId AS uuid), CAST(:taskId AS uuid))',
            ['groupId' => $groupId, 'taskId' => $taskId],
        );
    }

    private function insertRawAssetFile(string $assetId, string $fileId): void
    {
        $this->rawExec(
            'INSERT INTO asset_file (asset_id, file_id, position) VALUES (CAST(:assetId AS uuid), CAST(:fileId AS uuid), 0)',
            ['assetId' => $assetId, 'fileId' => $fileId],
        );
    }

    private function insertRawTaskUser(string $taskId, string $userId): void
    {
        $this->rawExec(
            'INSERT INTO task_users (id, task_id, user_id, status) VALUES (CAST(:id AS uuid), CAST(:taskId AS uuid), CAST(:userId AS uuid), :status)',
            [
                'id' => UidUtils::generateString(),
                'taskId' => $taskId,
                'userId' => $userId,
                'status' => 'Initial',
            ],
        );
    }

    private function insertRawAccountUser(string $accountId, string $userId): void
    {
        $this->rawExec(
            'INSERT INTO account_users (id, account_id, user_id, role, created_at) VALUES (CAST(:id AS uuid), CAST(:accountId AS uuid), CAST(:userId AS uuid), :role, NOW())',
            [
                'id' => UidUtils::generateString(),
                'accountId' => $accountId,
                'userId' => $userId,
                'role' => 'member',
            ],
        );
    }

    private function insertRawRefreshToken(string $userId): void
    {
        $this->rawExec(
            'INSERT INTO refresh_tokens (id, user_id, token_hash, family_id, created_at, expires_at, revoked_at) VALUES (CAST(:id AS uuid), CAST(:userId AS uuid), :hash, CAST(:familyId AS uuid), NOW(), NOW() + INTERVAL \'1 day\', NULL)',
            [
                'id' => UidUtils::generateString(),
                'userId' => $userId,
                'hash' => hash('sha256', UidUtils::generateString()),
                'familyId' => UidUtils::generateString(),
            ],
        );
    }
}
