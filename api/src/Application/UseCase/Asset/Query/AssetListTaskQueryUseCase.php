<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Query;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Task\TaskRepositoryInterface;

final readonly class AssetListTaskQueryUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private AssetRepositoryInterface $assetRepository,
    ) {
    }

    /** @return list<AssetViewModel> */
    public function execute(string $userId, string $taskId): array
    {
        $task = $this->taskRepository->findById($taskId) ?? throw TaskNotFoundException::forResource($taskId);

        $this->taskAccessPolicy->assertUserCanAccess($this->taskRepository->listUsers($task->id), $userId);

        return $this->assetRepository->listViewsByTaskId($taskId);
    }
}
