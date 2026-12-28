<?php

declare(strict_types=1);

namespace App\Presentation\Controller\Task;

use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Task\Action\TaskChangeStatusModel;
use App\Application\Model\Task\Action\TaskCreateModel;
use App\Application\UseCase\Task\Action\TaskChangeStatusUseCase;
use App\Application\UseCase\Task\Action\TaskCreateUseCase;
use App\Application\UseCase\Task\Action\TaskDeleteUseCase;
use App\Application\UseCase\Task\Query\TaskListQueryUseCase;
use App\Application\UseCase\Task\Query\TaskQueryUseCase;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/tasks', name: 'tasks_')]
#[IsGranted('ROLE_USER')]
#[IsGranted('ROLE_ACCOUNT')]
final class TaskController extends BaseController
{
    public function __construct(
        private readonly TaskListQueryUseCase $listTasks,
        private readonly TaskCreateUseCase $createTask,
        private readonly TaskQueryUseCase $getTask,
        private readonly TaskChangeStatusUseCase $changeTaskStatus,
        private readonly TaskDeleteUseCase $deleteTask,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = $this->listTasks->execute(
            accountId: $this->getCurrentAccountId(),
            userId: $this->getCurrentUserId(),
            pagination: $this->parse(fn () => PaginationModel::fromArray($request->query->all())),
        );

        return $this->json($page);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $task = $this->createTask->execute(
            $this->parse(fn () => TaskCreateModel::fromArray($this->requestPayload($request))),
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($task, Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'get', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function get(string $id): JsonResponse
    {
        $task = $this->getTask->execute(
            taskId: $id,
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($task);
    }

    #[Route('/{id}/status', name: 'change_status', methods: ['PATCH'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function changeStatus(string $id, Request $request): JsonResponse
    {
        $task = $this->changeTaskStatus->execute(
            $this->parse(fn () => TaskChangeStatusModel::fromArray($this->requestPayload($request))),
            taskId: $id,
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($task);
    }

    #[Route('/{id}', name: 'delete', methods: ['DELETE'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function delete(string $id): JsonResponse
    {
        $this->deleteTask->execute(
            taskId: $id,
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
