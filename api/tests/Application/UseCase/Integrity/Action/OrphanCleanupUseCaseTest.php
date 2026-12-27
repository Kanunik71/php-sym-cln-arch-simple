<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Integrity\Action;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Event\File\FileDetachedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Model\File\FileModel;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\UseCase\Integrity\Action\OrphanCleanupUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Common\IntValueTrait;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final class OrphanCleanupUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;
    use IntValueTrait;

    public function testRepairsOrphanLinksAndReferencesWithSideEffects(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $owner->getId(), name: 'Existing task');
        $group = $this->bed->createTaskGroupForTask($task->getId(), $owner->getId(), 'Existing group');
        $file = $this->bed->uploadTmpImage($owner->getId());
        $asset = $this->bed->createAsset(
            ownerId: $owner->getId(),
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );
        $child = $this->bed->createTask(ownerId: $owner->getId(), name: 'Child task');
        $missingId = UidUtils::generateString();

        $this->insertRawAssetTask($missingId, $task->getId());
        $this->insertRawAssetTask($asset->id, $missingId);
        $this->insertRawTaskGroupTask($group->getId(), $missingId);
        $this->insertRawAssetFile($missingId, $file->id);
        $this->insertRawTaskUser($task->getId(), $missingId);
        $this->insertRawTaskUser($missingId, $owner->getId());

        $this->rawExec(
            'UPDATE tasks SET parent_id = CAST(:missing AS uuid) WHERE id = CAST(:id AS uuid)',
            ['missing' => $missingId, 'id' => $child->getId()],
        );
        $this->rawExec(
            'UPDATE users SET avatar_file_id = CAST(:missing AS uuid) WHERE id = CAST(:id AS uuid)',
            ['missing' => $missingId, 'id' => $owner->getId()],
        );

        $this->insertRawRefreshToken($missingId);
        $this->insertRawPreferences($missingId);

        $storage = $this->bed->get(FileStorageInterface::class);
        $pendingUploadId = $this->insertRawUpload($missingId, 'Pending');
        $completedUploadId = $this->insertRawUpload($missingId, 'Completed');
        $pendingStagingKey = 'staging/'.$pendingUploadId;
        $completedStagingKey = 'staging/'.$completedUploadId;
        $storage->write($pendingStagingKey, 'x');
        $storage->write(FileModel::storageKey($pendingUploadId), 'x');
        $storage->write($completedStagingKey, 'x');
        $storage->write(FileModel::storageKey($completedUploadId), 'x');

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
            'SELECT COUNT(*) FROM file_uploads WHERE id = ANY(ARRAY[CAST(:pending AS uuid), CAST(:completed AS uuid)])',
            ['pending' => $pendingUploadId, 'completed' => $completedUploadId],
        ));

        $childAfter = $this->bed->findTaskById($child->getId());
        self::assertNotNull($childAfter);
        self::assertNull($childAfter->parentId);

        $ownerAfter = $this->bed->findUserById($owner->getId());
        self::assertNotNull($ownerAfter);
        self::assertNull($ownerAfter->avatarFileId);

        self::assertNotNull($this->bed->findAssetById($asset->id));

        $this->bed->relayOutbox();

        $this->assertDispatched(
            FileDetachedEvent::class,
            predicate: static fn (FileDetachedEvent $event): bool => $event->fileId === $file->id,
            resetTransport: false,
        );
        $this->assertDispatched(
            TaskGroupRecalculationByGroupIdsRequestedEvent::class,
            predicate: static fn (TaskGroupRecalculationByGroupIdsRequestedEvent $event): bool => in_array($group->getId(), $event->taskGroupIds, true),
        );

        self::assertFalse($storage->exists($pendingStagingKey));
        self::assertFalse($storage->exists(FileModel::storageKey($pendingUploadId)));
        self::assertTrue($storage->exists($completedStagingKey));
        self::assertTrue($storage->exists(FileModel::storageKey($completedUploadId)));

        $second = $useCase->execute();
        self::assertSame(0, $second->repaired);
    }

    public function testCleansOwnedAggregatesOfMissingUser(): void
    {
        $missing = $this->bed->createUser(email: 'missing-owner@example.com');
        $missingId = $missing->getId();
        $other = $this->bed->createUser(email: 'alive-owner@example.com');
        $ownedTask = $this->bed->createTask(ownerId: $missingId, name: 'Owned task');
        $otherTask = $this->bed->createTask(
            ownerId: $other->getId(),
            name: 'Shared task',
            users: [
                TaskUserModel::create($missingId, TaskUserStatusEnum::Active),
                TaskUserModel::create($other->getId(), TaskUserStatusEnum::Active),
            ],
        );
        $file = $this->bed->uploadTmpImage($missingId);
        $asset = $this->bed->createAsset(
            ownerId: $missingId,
            taskIds: [$ownedTask->getId()],
            imageFileIds: [$file->id],
        );
        $group = $this->bed->createTaskGroupForTask($ownedTask->getId(), $missingId, 'Owned group');
        $this->insertRawRefreshToken($missingId);
        $uploadId = $this->insertRawUpload($missingId, 'Pending');
        $storage = $this->bed->get(FileStorageInterface::class);
        $storage->write('staging/'.$uploadId, 'x');

        $this->rawExec(
            'DELETE FROM users WHERE id = CAST(:id AS uuid)',
            ['id' => $missingId],
        );

        $this->bed->clear();

        $useCase = $this->bed->get(OrphanCleanupUseCase::class);
        $result = $useCase->execute();

        self::assertGreaterThan(0, $result->repaired);
        $this->bed->clear();

        self::assertNull($this->bed->findUserById($missingId));
        self::assertNull($this->bed->findTaskById($ownedTask->getId()));
        self::assertNull($this->bed->findAssetById($asset->id));
        self::assertNull($this->bed->findFileById($file->id));
        self::assertNull($this->bed->findTaskGroupById($group->id));
        self::assertNull($this->bed->findNotificationPreferences($missingId));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM refresh_tokens WHERE user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM file_uploads WHERE id = CAST(:id AS uuid)',
            ['id' => $uploadId],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM task_users WHERE user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));

        $remainingTask = $this->bed->findTaskById($otherTask->getId());
        self::assertNotNull($remainingTask);
        $remainingUsers = $this->bed->taskRepository()->listUsers($remainingTask->getId());
        self::assertCount(1, $remainingUsers);
        self::assertSame($other->getId(), $remainingUsers[0]->userId);

        $this->bed->relayOutbox();
        self::assertFalse($storage->exists(FileModel::storageKey($file->id)));
        self::assertFalse($storage->exists('staging/'.$uploadId));

        self::assertSame(0, $useCase->execute()->repaired);
    }

    private function connection(): Connection
    {
        return $this->bed->get(EntityManagerInterface::class)->getConnection();
    }

    /**
     * @param array<string, string> $params
     */
    private function rawExec(string $sql, array $params = []): void
    {
        $this->connection()->executeStatement($sql, $params);
    }

    /**
     * @param array<string, string> $params
     */
    private function rawCount(string $sql, array $params = []): int
    {
        return self::intValue($this->connection()->fetchOne($sql, $params));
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

    private function insertRawPreferences(string $userId): void
    {
        $this->rawExec(
            'INSERT INTO user_notification_preferences (id, user_id, preferences, created_at, updated_at) VALUES (CAST(:id AS uuid), CAST(:userId AS uuid), \'{}\'::jsonb, NOW(), NOW())',
            [
                'id' => UidUtils::generateString(),
                'userId' => $userId,
            ],
        );
    }

    private function insertRawUpload(string $ownerId, string $status): string
    {
        $id = UidUtils::generateString();
        $this->rawExec(
            'INSERT INTO file_uploads (id, owner_id, original_name, mime_type, size_bytes, staging_key, status, expires_at, created_at, updated_at) VALUES (CAST(:id AS uuid), CAST(:ownerId AS uuid), :name, :mime, 1, :stagingKey, :status, NOW() + INTERVAL \'1 hour\', NOW(), NOW())',
            [
                'id' => $id,
                'ownerId' => $ownerId,
                'name' => 'file.jpg',
                'mime' => 'image/jpeg',
                'stagingKey' => 'staging/'.$id,
                'status' => $status,
            ],
        );

        return $id;
    }
}
