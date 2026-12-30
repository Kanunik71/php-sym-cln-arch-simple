<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Relations\Task;

use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use App\Infrastructure\Persistence\Doctrine\Relations\DoctrineRelations;
use App\Infrastructure\Persistence\Doctrine\Relations\DoctrineRelationsFactory;
use App\Shared\Utils\UidUtils;

/**
 * Queues read relations required by task models into DoctrineRelations;
 * callers flush them with DoctrineRelations::load().
 */
final readonly class TaskRelationsLoader
{
    public function __construct(
        private DoctrineRelationsFactory $relationsFactory,
    ) {
    }

    /**
     * @param list<TaskEntity> $tasks
     */
    public function prepareView(
        array $tasks,
        string $accountId,
        ?DoctrineRelations $relations = null,
    ): DoctrineRelations {
        $relations ??= $this->relationsFactory->create();

        if ($tasks === []) {
            return $relations;
        }

        $taskIds = array_map(
            static fn (TaskEntity $task): string => UidUtils::toString($task->getId()),
            $tasks,
        );

        $relations->taskUsers->addIds($taskIds, $accountId);

        return $relations;
    }

    /**
     * @param list<string> $taskIds
     */
    public function prepareUsers(
        array $taskIds,
        ?string $accountId = null,
        ?DoctrineRelations $relations = null,
    ): DoctrineRelations {
        $relations ??= $this->relationsFactory->create();

        if ($taskIds === []) {
            return $relations;
        }

        $relations->taskUsers->addIds($taskIds, $accountId ?? '');

        return $relations;
    }
}
