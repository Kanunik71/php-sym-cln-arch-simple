<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Retention\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Enum\TaskGroup\TaskGroupStatusEnum;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\File\FileModel;
use App\Application\Model\File\FileUploadModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Model\Task\TaskModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Model\TaskGroup\TaskGroupModel;
use App\Application\Model\User\Action\UserRegisterModel;
use App\Application\Model\User\UserModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use App\Application\UseCase\Retention\Action\DeletedCleanupUseCase;
use App\Application\UseCase\User\Action\UserRegisterUseCase;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\DatabaseRawSqlTrait;
use DateTimeImmutable;

final class DeletedCleanupUseCaseTest extends DatabaseTestCase
{
    use DatabaseRawSqlTrait;

    public function testPurgesExpiredFilesAndKeepsFreshSoftDeletedRows(): void
    {
        $user = $this->createUser('owner@example.com');
        $account = $this->createAccount($user->getId());
        $accountId = $account->id;
        $expiredFile = $this->createFile($accountId, $user->getId());
        $freshFile = $this->createFile($accountId, $user->getId());
        $storage = $this->bed->get(FileStorageInterface::class);
        $storage->write($expiredFile->storageKey, 'x');
        $storage->write($freshFile->storageKey, 'x');

        $this->setFileDeletedAt($expiredFile->id, new DateTimeImmutable('-40 days'));
        $this->setFileDeletedAt($freshFile->id, new DateTimeImmutable('-2 days'));
        $this->bed->clear();

        $useCase = $this->createUseCase();
        $purged = $useCase->execute();

        self::assertSame(1, $purged);
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM files WHERE id = CAST(:id AS uuid)',
            ['id' => $expiredFile->id],
        ));
        self::assertSame(1, $this->rawCount(
            'SELECT COUNT(*) FROM files WHERE id = CAST(:id AS uuid)',
            ['id' => $freshFile->id],
        ));

        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($expiredFile->storageKey));
        self::assertTrue($storage->exists($freshFile->storageKey));

        self::assertSame(0, $useCase->execute());
    }

    public function testPurgesExpiredAccountTreeAndKeepsGlobalAvatar(): void
    {
        $user = $this->createUser('owner@example.com');
        $account = $this->createAccount($user->getId());
        $accountId = $account->id;

        $task = $this->createTask($accountId, $user->getId(), [TaskUserModel::create($user->getId(), TaskUserStatusEnum::Active)]);
        $group = $this->createTaskGroup($accountId, $user->getId());
        $this->bed->run(fn () => $this->bed->taskGroupTaskLink()->attach($group->id, $task->id));
        $scopedFile = $this->createFile($accountId, $user->getId());
        $asset = $this->createAsset($accountId, $user->getId());
        $this->bed->run(fn () => $this->bed->assetTaskLink()->attach($asset->id, $task->id));
        $this->bed->run(fn () => $this->bed->assetImageLink()->replace($asset->id, [$scopedFile->id]));
        $globalFile = $this->createGlobalFile($user->getId());
        $this->savePreferencesFor($user->getId(), $accountId);

        $storage = $this->bed->get(FileStorageInterface::class);
        $storage->write($scopedFile->storageKey, 'x');
        $storage->write($globalFile->storageKey, 'x');
        $upload = $this->createUpload($accountId, $user->getId(), FileUploadStatusEnum::Pending);
        $storage->write($upload->stagingKey, 'x');
        $storage->write(FileModel::storageKey($upload->id), 'x');

        $this->insertRawRefreshToken($user->getId(), $accountId);
        $this->rawExec(
            'UPDATE accounts SET deleted_at = :deletedAt WHERE id = CAST(:id AS uuid)',
            ['deletedAt' => (new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'), 'id' => $accountId],
        );
        $this->bed->clear();

        $purged = $this->createUseCase()->execute();

        self::assertGreaterThan(0, $purged);
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM accounts WHERE id = CAST(:id AS uuid)',
            ['id' => $accountId],
        ));
        self::assertNull($this->bed->taskRepository()->findById($task->id, $accountId));
        self::assertNull($this->bed->taskGroupRepository()->findById($group->id, $accountId));
        self::assertNull($this->bed->assetRepository()->findById($asset->id, $accountId));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM files WHERE id = CAST(:id AS uuid)',
            ['id' => $scopedFile->id],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM account_users WHERE account_id = CAST(:id AS uuid)',
            ['id' => $accountId],
        ));
        self::assertNull(
            $this->bed->notificationPreferenceRepository()->findByOwnerId($user->getId(), $accountId),
        );
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM file_uploads WHERE id = CAST(:id AS uuid)',
            ['id' => $upload->id],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM refresh_tokens WHERE account_id = CAST(:id AS uuid)',
            ['id' => $accountId],
        ));

        self::assertNotNull($this->bed->userRepository()->findById($user->getId()));
        self::assertSame(1, $this->rawCount(
            'SELECT COUNT(*) FROM files WHERE id = CAST(:id AS uuid) AND account_id IS NULL',
            ['id' => $globalFile->id],
        ));

        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($scopedFile->storageKey));
        self::assertFalse($storage->exists($upload->stagingKey));
        self::assertFalse($storage->exists(FileModel::storageKey($upload->id)));
        self::assertTrue($storage->exists($globalFile->storageKey));

        self::assertSame(0, $this->createUseCase()->execute());
    }

    public function testPurgesExpiredUser(): void
    {
        $user = $this->createUser('leaving@example.com');
        $owner = $this->createUser('owner@example.com');
        $account = $this->createAccount($owner->getId());
        $accountId = $account->id;
        $this->addMember($accountId, $user->getId());
        $task = $this->createTask($accountId, $user->getId(), [
            TaskUserModel::create($user->getId(), TaskUserStatusEnum::Active),
        ]);
        $this->savePreferencesFor($user->getId(), $accountId);

        $storage = $this->bed->get(FileStorageInterface::class);
        $upload = $this->createUpload($accountId, $user->getId(), FileUploadStatusEnum::Pending);
        $storage->write($upload->stagingKey, 'x');
        $storage->write(FileModel::storageKey($upload->id), 'x');
        $avatar = $this->createGlobalFile($user->getId());
        $storage->write($avatar->storageKey, 'x');
        $this->setFileDeletedAt($avatar->id, new DateTimeImmutable('-40 days'));
        $this->insertRawRefreshToken($user->getId(), null);

        $this->rawExec(
            'UPDATE users SET deleted_at = :deletedAt WHERE id = CAST(:id AS uuid)',
            ['deletedAt' => (new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'), 'id' => $user->getId()],
        );
        $this->bed->clear();
        self::assertTrue($this->bed->userExistsByEmail('leaving@example.com'));

        $purged = $this->createUseCase()->execute();

        self::assertGreaterThan(0, $purged);
        self::assertNull($this->bed->userRepository()->findById($user->getId()));
        self::assertFalse($this->bed->userExistsByEmail('leaving@example.com'));
        $registered = $this->bed->get(UserRegisterUseCase::class)->execute(new UserRegisterModel(
            email: new EmailVo('leaving@example.com'),
            password: 'secret123',
        ));
        self::assertNotSame('', $registered->id);
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM users WHERE id = CAST(:id AS uuid)',
            ['id' => $user->getId()],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM task_users WHERE user_id = CAST(:id AS uuid)',
            ['id' => $user->getId()],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM account_users WHERE user_id = CAST(:id AS uuid)',
            ['id' => $user->getId()],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM refresh_tokens WHERE user_id = CAST(:id AS uuid)',
            ['id' => $user->getId()],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM file_uploads WHERE id = CAST(:id AS uuid)',
            ['id' => $upload->id],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM files WHERE id = CAST(:id AS uuid)',
            ['id' => $avatar->id],
        ));
        self::assertNull(
            $this->bed->notificationPreferenceRepository()->findByOwnerId($user->getId(), $accountId),
        );

        $remainingTask = $this->bed->taskRepository()->findById($task->id, $accountId);
        self::assertNotNull($remainingTask);
        self::assertSame($user->getId(), $remainingTask->ownerId);

        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($upload->stagingKey));
        self::assertFalse($storage->exists(FileModel::storageKey($upload->id)));
        self::assertFalse($storage->exists($avatar->storageKey));
    }

    private function createUseCase(): DeletedCleanupUseCase
    {
        return new DeletedCleanupUseCase(
            retentionRepository: $this->bed->retentionRepository(),
            storagePurgeService: $this->bed->get(StoragePurgeService::class),
            transactionManager: $this->bed->get(TransactionManagerInterface::class),
            retentionDays: 30,
            batchSize: 2,
            batchJitterMs: 0,
        );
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
    private function createTask(string $accountId, string $ownerId, array $users = []): TaskModel
    {
        $now = new DateTimeImmutable();

        return $this->bed->run(fn (): TaskModel => $this->bed->taskRepository()->save(
            new TaskModel(
                id: UidUtils::generateString(),
                accountId: $accountId,
                ownerId: $ownerId,
                name: 'Task',
                parentId: null,
                estimateTime: null,
                status: TaskStatusEnum::Initial,
                createdAt: $now,
                updatedAt: $now,
            ),
            users: $users,
        ));
    }

    private function createTaskGroup(string $accountId, string $ownerId): TaskGroupModel
    {
        return $this->bed->run(fn (): TaskGroupModel => $this->bed->taskGroupRepository()->save(
            new TaskGroupModel(
                id: UidUtils::generateString(),
                accountId: $accountId,
                ownerId: $ownerId,
                name: 'Group',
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
            FileModel::createTemporary(
                ownerId: $ownerId,
                originalName: 'file.jpg',
                mimeType: 'image/jpeg',
                sizeBytes: 1,
                accountId: $accountId,
            ),
        ));
    }

    private function createGlobalFile(string $ownerId): FileModel
    {
        return $this->bed->run(fn (): FileModel => $this->bed->fileRepository()->save(
            FileModel::createTemporary(
                ownerId: $ownerId,
                originalName: 'avatar.jpg',
                mimeType: 'image/jpeg',
                sizeBytes: 1,
                accountId: null,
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

    private function setFileDeletedAt(string $fileId, DateTimeImmutable $deletedAt): void
    {
        $this->rawExec(
            'UPDATE files SET deleted_at = :deletedAt WHERE id = CAST(:id AS uuid)',
            ['deletedAt' => $deletedAt->format('Y-m-d H:i:s'), 'id' => $fileId],
        );
    }

    private function insertRawRefreshToken(string $userId, ?string $accountId): void
    {
        $accountValue = $accountId === null ? 'NULL' : 'CAST(:accountId AS uuid)';
        $params = [
            'id' => UidUtils::generateString(),
            'userId' => $userId,
            'hash' => hash('sha256', UidUtils::generateString()),
            'familyId' => UidUtils::generateString(),
        ];
        if ($accountId !== null) {
            $params['accountId'] = $accountId;
        }

        $this->rawExec(
            'INSERT INTO refresh_tokens (id, user_id, account_id, token_hash, family_id, created_at, expires_at, revoked_at) VALUES (CAST(:id AS uuid), CAST(:userId AS uuid), '.$accountValue.', :hash, CAST(:familyId AS uuid), NOW(), NOW() + INTERVAL \'1 day\', NULL)',
            $params,
        );
    }
}
