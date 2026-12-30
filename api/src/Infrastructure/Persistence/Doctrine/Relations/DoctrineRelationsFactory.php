<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Relations;

use App\Infrastructure\Persistence\Doctrine\Entity\AssetFileEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Query\Asset\AssetEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Query\Asset\AssetFileEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Query\Task\TaskUserEntityFetcher;
use App\Infrastructure\Persistence\Doctrine\Query\Task\TaskUserRow;
use App\Infrastructure\Persistence\Doctrine\Query\User\UserEntityFetcher;
use App\Shared\Utils\UidUtils;

/**
 * Stateless factory of per-read DoctrineRelations instances; wires typed
 * relation buckets to entity fetchers.
 */
final readonly class DoctrineRelationsFactory
{
    public function __construct(
        private UserEntityFetcher $userEntityFetcher,
        private AssetEntityFetcher $assetEntityFetcher,
        private AssetFileEntityFetcher $assetFileEntityFetcher,
        private TaskUserEntityFetcher $taskUserEntityFetcher,
    ) {
    }

    public function create(): DoctrineRelations
    {
        /** @var EntityRelationMap<UserEntity> $users */
        $users = new EntityRelationMap(
            load: fn (array $ids, string $scope): array => $this->userEntityFetcher->listByIds($ids),
            idOf: static fn (UserEntity $user): string => UidUtils::toString($user->getId()),
        );

        /** @var ListRelationMap<AssetFileEntity> $assetFiles */
        $assetFiles = new ListRelationMap(
            load: fn (array $ids, string $scope): array => $this->assetFileEntityFetcher->listByAssetIds($ids),
        );

        /** @var ListRelationMap<TaskEntity> $assetTasks */
        $assetTasks = new ListRelationMap(
            load: fn (array $ids, string $scope): array => $this->assetEntityFetcher->listTasksByAssetIds($ids, $scope),
        );

        /** @var ListRelationMap<TaskUserRow> $taskUsers */
        $taskUsers = new ListRelationMap(
            load: fn (array $ids, string $scope): array => $this->taskUserEntityFetcher->listByTaskIds(
                $ids,
                $scope !== '' ? $scope : null,
            ),
        );

        return new DoctrineRelations(
            users: $users,
            assetFiles: $assetFiles,
            assetTasks: $assetTasks,
            taskUsers: $taskUsers,
        );
    }
}
