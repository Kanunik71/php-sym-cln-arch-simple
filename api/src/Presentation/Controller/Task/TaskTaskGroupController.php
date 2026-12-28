<?php

declare(strict_types=1);

namespace App\Presentation\Controller\Task;

use App\Application\Model\TaskGroup\Action\TaskGroupCreateModel;
use App\Application\UseCase\TaskGroup\Action\TaskGroupAttachTaskUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupCreateUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupDeleteUseCase;
use App\Application\UseCase\TaskGroup\Action\TaskGroupRemoveTaskUseCase;
use App\Application\UseCase\TaskGroup\Query\TaskGroupListQueryUseCase;
use App\Application\UseCase\TaskGroup\Query\TaskGroupQueryUseCase;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/tasks/{taskId}/task-groups', name: 'task_task_groups_', requirements: ['taskId' => '[0-9a-fA-F-]{36}'])]
#[IsGranted('ROLE_USER')]
#[IsGranted('ROLE_ACCOUNT')]
final class TaskTaskGroupController extends BaseController
{
    public function __construct(
        private readonly TaskGroupListQueryUseCase $listTaskGroups,
        private readonly TaskGroupCreateUseCase $createTaskGroup,
        private readonly TaskGroupAttachTaskUseCase $attachTaskToTaskGroup,
        private readonly TaskGroupQueryUseCase $getTaskGroup,
        private readonly TaskGroupDeleteUseCase $deleteTaskGroup,
        private readonly TaskGroupRemoveTaskUseCase $removeTaskFromTaskGroup,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(string $taskId): JsonResponse
    {
        $taskGroups = $this->listTaskGroups->execute(
            userId: $this->getCurrentUserId(),
            taskId: $taskId,
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($taskGroups);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(string $taskId, Request $request): JsonResponse
    {
        $payload = $this->parse(fn () => TaskGroupCreateModel::fromArray($this->requestPayload($request)));

        $taskGroup = $this->createTaskGroup->execute(
            $payload,
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
            taskId: $taskId,
        );

        return $this->json($taskGroup, Response::HTTP_CREATED);
    }

    #[Route('/{id}/attach', name: 'attach', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function attach(string $taskId, string $id): JsonResponse
    {
        $taskGroup = $this->attachTaskToTaskGroup->execute(
            userId: $this->getCurrentUserId(),
            taskId: $taskId,
            taskGroupId: $id,
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($taskGroup);
    }

    #[Route('/{id}', name: 'get', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function get(string $taskId, string $id): JsonResponse
    {
        $taskGroup = $this->getTaskGroup->execute(
            userId: $this->getCurrentUserId(),
            taskId: $taskId,
            taskGroupId: $id,
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($taskGroup);
    }

    #[Route('/{id}', name: 'delete', methods: ['DELETE'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function delete(string $taskId, string $id): JsonResponse
    {
        $this->deleteTaskGroup->execute(
            userId: $this->getCurrentUserId(),
            taskId: $taskId,
            taskGroupId: $id,
            accountId: $this->getCurrentAccountId(),
        );

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/{id}/tasks/{removeTaskId}', name: 'remove_task', methods: ['DELETE'], requirements: ['id' => '[0-9a-fA-F-]{36}', 'removeTaskId' => '[0-9a-fA-F-]{36}'])]
    public function removeTask(string $taskId, string $id, string $removeTaskId): JsonResponse
    {
        $taskGroup = $this->removeTaskFromTaskGroup->execute(
            userId: $this->getCurrentUserId(),
            taskId: $taskId,
            taskGroupId: $id,
            removeTaskId: $removeTaskId,
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($taskGroup);
    }
}
