<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Model\Task\TaskUserModel;
use App\Infrastructure\Persistence\Doctrine\Relations\DoctrineRelationsFactory;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Tool\SqlQueryCaptureTrait;

final class DoctrineRelationsTest extends DatabaseTestCase
{
    use SqlQueryCaptureTrait;

    public function testUsersBucketDeduplicatesAcrossCallsAndCachesMisses(): void
    {
        $first = $this->bed->seedDefaultUser();
        $second = $this->bed->createUser(email: 'second@example.com');
        $third = $this->bed->createUser(email: 'third@example.com');
        $relations = $this->relationsFactory()->create();

        $firstStatements = $this->captureSql(function () use ($relations, $first, $second): void {
            $relations->users->addIds([$first->id, $second->id, $first->id]);
            $relations->load();
        });

        self::assertCount(1, $firstStatements);
        self::assertNotNull($relations->users->getById($first->id));
        self::assertNotNull($relations->users->getById($second->id));
        self::assertNull($relations->users->getById($third->id));

        $secondStatements = $this->captureSql(function () use ($relations, $second, $third): void {
            $relations->users->addIds([$second->id, $third->id]);
            $relations->load();
        });

        self::assertCount(1, $secondStatements);
        self::assertNotNull($relations->users->getById($second->id));
        self::assertNotNull($relations->users->getById($third->id));

        $missingId = UidUtils::randomUid();
        $missingStatements = $this->captureSql(function () use ($relations, $missingId): void {
            $relations->users->addIds([$missingId]);
            $relations->load();
        });

        self::assertCount(1, $missingStatements);
        self::assertNull($relations->users->getById($missingId));

        $repeatMissingStatements = $this->captureSql(function () use ($relations, $missingId): void {
            $relations->users->addIds([$missingId]);
            $relations->load();
        });

        self::assertCount(0, $repeatMissingStatements);

        $emptyRelations = $this->relationsFactory()->create();
        $emptyStatements = $this->captureSql(function () use ($emptyRelations): void {
            $emptyRelations->load();
            $emptyRelations->users->addIds([]);
            $emptyRelations->assetFiles->addIds([]);
            $emptyRelations->assetTasks->addIds([], UidUtils::randomUid());
            $emptyRelations->taskUsers->addIds([], UidUtils::randomUid());
            $emptyRelations->load();
        });

        self::assertCount(0, $emptyStatements);
    }

    public function testAssetFilesBucketGroupsOrderedByPositionAndCachesEmptyResults(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $firstFile = $this->bed->uploadTmpImage($accountId, $owner->getId(), 'first.jpg');
        $secondFile = $this->bed->uploadTmpImage($accountId, $owner->getId(), 'second.jpg');
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $owner->getId(),
            name: 'With files',
            imageFileIds: [$secondFile->id, $firstFile->id],
        );
        $emptyAsset = $this->bed->createAsset(accountId: $accountId, ownerId: $owner->getId(), name: 'Empty asset');
        $relations = $this->relationsFactory()->create();

        $statements = $this->captureSql(function () use ($relations, $asset, $emptyAsset): void {
            $relations->assetFiles->addIds([$asset->id, $emptyAsset->id, $asset->id]);
            $relations->load();
        });

        self::assertCount(1, $statements);
        self::assertCount(2, $relations->assetFiles->get($asset->id));
        self::assertSame(0, $relations->assetFiles->get($asset->id)[0]->getPosition());
        self::assertSame(1, $relations->assetFiles->get($asset->id)[1]->getPosition());
        self::assertSame([], $relations->assetFiles->get($emptyAsset->id));
        self::assertSame([], $relations->assetFiles->get($asset->id, 'other-scope'));

        $repeatStatements = $this->captureSql(function () use ($relations, $asset, $emptyAsset): void {
            $relations->assetFiles->addIds([$asset->id, $emptyAsset->id]);
            $relations->load();
        });

        self::assertCount(0, $repeatStatements);
        self::assertSame([$asset->id => $relations->assetFiles->get($asset->id)], $relations->assetFiles->all());
    }

    public function testTaskUsersBucketGroupsByScopeAndHidesSoftDeletedTasks(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $participant = $this->bed->createUser(email: 'participant@example.com');
        $this->bed->addAccountMember($accountId, $participant->getId());
        $task = $this->bed->createTask(
            $accountId,
            $owner->getId(),
            'Task with participants',
            users: [
                TaskUserModel::create($owner->getId(), TaskUserStatusEnum::Active),
                TaskUserModel::create($participant->getId(), TaskUserStatusEnum::Initial),
            ],
        );
        $emptyTask = $this->bed->createTask($accountId, $owner->getId(), 'Empty task');
        $relations = $this->relationsFactory()->create();

        $statements = $this->captureSql(function () use ($relations, $task, $emptyTask, $accountId): void {
            $relations->taskUsers->addIds([$task->getId(), $emptyTask->getId()], $accountId);
            $relations->load();
        });

        self::assertCount(1, $statements);
        self::assertCount(2, $relations->taskUsers->get($task->getId(), $accountId));
        self::assertSame([], $relations->taskUsers->get($emptyTask->getId(), $accountId));
        self::assertSame([], $relations->taskUsers->get($task->getId()));
        self::assertSame(
            [$task->getId() => $relations->taskUsers->get($task->getId(), $accountId), $emptyTask->getId() => []],
            $relations->taskUsers->all($accountId),
        );

        $unscopedRelations = $this->relationsFactory()->create();
        $unscopedStatements = $this->captureSql(function () use ($unscopedRelations, $task): void {
            $unscopedRelations->taskUsers->addIds([$task->getId()]);
            $unscopedRelations->load();
        });

        self::assertCount(1, $unscopedStatements);
        self::assertCount(2, $unscopedRelations->taskUsers->get($task->getId()));

        $this->bed->run(fn () => $this->bed->taskRepository()->delete($task));
        $this->bed->clear();
        $freshRelations = $this->relationsFactory()->create();

        $afterDeleteStatements = $this->captureSql(function () use ($freshRelations, $task, $accountId): void {
            $freshRelations->taskUsers->addIds([$task->getId()], $accountId);
            $freshRelations->load();
        });

        self::assertCount(1, $afterDeleteStatements);
        self::assertSame([], $freshRelations->taskUsers->get($task->getId(), $accountId));
    }

    public function testAssetTasksBucketRelatesTasksPerAccountAndSkipsMissingTasks(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $otherAccountId = $this->bed->createAccountFor($owner->getId(), 'Other account');
        $activeTask = $this->bed->createActiveTask($accountId, $owner->getId(), 'Active task');
        $finishedTask = $this->bed->createFinishedTask($accountId, $owner->getId(), 'Finished task');
        $foreignTask = $this->bed->createActiveTask($otherAccountId, $owner->getId(), 'Foreign task');
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $owner->getId(),
            name: 'Asset with tasks',
            taskIds: [$activeTask->getId(), $finishedTask->getId(), $foreignTask->getId()],
        );
        $emptyAsset = $this->bed->createAsset(accountId: $accountId, ownerId: $owner->getId(), name: 'Empty asset');
        $relations = $this->relationsFactory()->create();

        $statements = $this->captureSql(function () use ($relations, $asset, $emptyAsset, $accountId): void {
            $relations->assetTasks->addIds([$asset->id, $emptyAsset->id, $asset->id], $accountId);
            $relations->load();
        });

        self::assertCount(2, $statements);
        self::assertCount(1, preg_grep('/FROM asset_task /', $statements) ?: []);
        self::assertCount(1, preg_grep('/FROM tasks /', $statements) ?: []);
        self::assertEqualsCanonicalizing(
            [$activeTask->getId(), $finishedTask->getId()],
            array_map(
                static fn ($task): string => UidUtils::toString($task->getId()),
                $relations->assetTasks->get($asset->id, $accountId),
            ),
        );
        self::assertSame([], $relations->assetTasks->get($emptyAsset->id, $accountId));
        self::assertSame([], $relations->assetTasks->get($asset->id, $otherAccountId));
        self::assertSame([], $relations->assetTasks->get($asset->id));

        $repeatStatements = $this->captureSql(function () use ($relations, $asset, $emptyAsset, $accountId): void {
            $relations->assetTasks->addIds([$asset->id, $emptyAsset->id], $accountId);
            $relations->load();
        });

        self::assertCount(0, $repeatStatements);
        self::assertSame(
            [$asset->id => $relations->assetTasks->get($asset->id, $accountId)],
            $relations->assetTasks->all($accountId),
        );

        $this->bed->run(fn () => $this->bed->taskRepository()->delete($activeTask));
        $this->bed->clear();
        $freshRelations = $this->relationsFactory()->create();

        $afterDeleteStatements = $this->captureSql(function () use ($freshRelations, $asset, $accountId): void {
            $freshRelations->assetTasks->addIds([$asset->id], $accountId);
            $freshRelations->load();
        });

        self::assertCount(2, $afterDeleteStatements);
        self::assertEqualsCanonicalizing(
            [$finishedTask->getId()],
            array_map(
                static fn ($task): string => UidUtils::toString($task->getId()),
                $freshRelations->assetTasks->get($asset->id, $accountId),
            ),
        );
    }

    public function testLoadFlushesOnlyQueuedBucketsAndIsIdempotent(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createActiveTask($accountId, $owner->getId(), 'Task');
        $file = $this->bed->uploadTmpImage($accountId, $owner->getId(), 'image.jpg');
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $owner->getId(),
            name: 'Asset',
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );
        $relations = $this->relationsFactory()->create();
        $relations->users->addIds([$owner->getId()]);

        $usersStatements = $this->captureSql(fn () => $relations->load());

        self::assertCount(1, $usersStatements);

        $relations->assetFiles->addIds([$asset->id]);
        $relations->assetTasks->addIds([$asset->id], $accountId);
        $relations->taskUsers->addIds([$task->getId()], $accountId);

        $restStatements = $this->captureSql(fn () => $relations->load());

        self::assertCount(4, $restStatements);
        self::assertNotNull($relations->users->getById($owner->getId()));
        self::assertCount(1, $relations->assetFiles->get($asset->id));
        self::assertCount(1, $relations->assetTasks->get($asset->id, $accountId));
        self::assertCount(1, $relations->taskUsers->get($task->getId(), $accountId));

        $repeatStatements = $this->captureSql(fn () => $relations->load());

        self::assertCount(0, $repeatStatements);
    }

    private function relationsFactory(): DoctrineRelationsFactory
    {
        $factory = $this->bed->get(DoctrineRelationsFactory::class);
        self::assertInstanceOf(DoctrineRelationsFactory::class, $factory);

        return $factory;
    }
}
