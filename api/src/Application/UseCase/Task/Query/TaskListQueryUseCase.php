<?php

declare(strict_types=1);

namespace App\Application\UseCase\Task\Query;

use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Task\Read\TaskPageModel;
use App\Application\Port\Task\TaskRepositoryInterface;

final readonly class TaskListQueryUseCase
{
    public function __construct(
        private TaskRepositoryInterface $taskRepository,
    ) {
    }

    public function execute(string $accountId, string $userId, PaginationModel $pagination): TaskPageModel
    {
        return $this->taskRepository->listViewPageByUserId($accountId, $userId, $pagination);
    }
}
