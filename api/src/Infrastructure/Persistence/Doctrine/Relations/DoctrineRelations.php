<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Relations;

use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Query\Task\TaskUserRow;

/**
 * Per-read-operation registry of typed relation buckets (entities by id and
 * child lists by parent id). Queue ids with addIds() and call load() to fetch
 * everything queued; misses are cached until this instance is discarded.
 */
final readonly class DoctrineRelations
{
    /** @var EntityRelationMap<UserEntity> */
    public EntityRelationMap $users;

    /** @var ListRelationMap<AssetFileEntity> */
    public ListRelationMap $assetFiles;

    /** @var ListRelationMap<TaskEntity> */
    public ListRelationMap $assetTasks;

    /** @var ListRelationMap<TaskUserRow> */
    public ListRelationMap $taskUsers;

    /**
     * @param EntityRelationMap<UserEntity>    $users
     * @param ListRelationMap<AssetFileEntity> $assetFiles
     * @param ListRelationMap<TaskEntity>      $assetTasks
     * @param ListRelationMap<TaskUserRow>     $taskUsers
     */
    public function __construct(
        EntityRelationMap $users,
        ListRelationMap $assetFiles,
        ListRelationMap $assetTasks,
        ListRelationMap $taskUsers,
    ) {
        $this->users = $users;
        $this->assetFiles = $assetFiles;
        $this->assetTasks = $assetTasks;
        $this->taskUsers = $taskUsers;
    }

    public function load(): void
    {
        $this->users->load();
        $this->assetFiles->load();
        $this->assetTasks->load();
        $this->taskUsers->load();
    }
}
