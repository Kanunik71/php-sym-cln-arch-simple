<?php

declare(strict_types=1);

namespace App\Application\Service\Task\Action;

use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Utils\Collection\ArrayUtils;

final readonly class TaskDeleteService
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private TaskGroupRepositoryInterface $taskGroupRepository,
        private TaskGroupTaskLinkInterface $taskGroupTaskLink,
        private AssetTaskLinkInterface $assetTaskLink,
        private OutboxRepositoryInterface $outbox,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $taskId, string $userId): void
    {
        $this->transactionManager->run(
            function () use ($taskId, $userId): void {
                $task = $this->taskRepository->lockForUpdateByIds([$taskId])[$taskId]
                    ?? throw TaskNotFoundException::forResource($taskId);

                $this->taskAccessPolicy->assertOwner($task->ownerId, $userId);

                $affectedGroupIds = ArrayUtils::ids(
                    $this->taskGroupRepository->listByTaskId($taskId),
                );

                $affectedAssetIds = $this->assetTaskLink->listAssetIdsByTaskId($taskId);

                $this->detachFromGroups($taskId, $affectedGroupIds);
                $this->detachFromAssets($taskId, $affectedAssetIds);

                $this->taskRepository->delete($task);

                if ($affectedGroupIds !== []) {
                    $this->outbox->addMessage(new TaskGroupRecalculationByGroupIdsRequestedEvent(
                        taskGroupIds: $affectedGroupIds,
                    ));
                }
            },
        );
    }

    /**
     * @param list<string> $taskGroupIds
     */
    private function detachFromGroups(string $taskId, array $taskGroupIds): void
    {
        foreach ($taskGroupIds as $taskGroupId) {
            $this->taskGroupTaskLink->detach($taskGroupId, $taskId);
        }
    }

    /**
     * @param list<string> $assetIds
     */
    private function detachFromAssets(string $taskId, array $assetIds): void
    {
        foreach ($assetIds as $assetId) {
            $this->assetTaskLink->detach($assetId, $taskId);
        }
    }
}
