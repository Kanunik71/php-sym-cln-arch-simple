<?php

declare(strict_types=1);

namespace App\Presentation\Controller\Task;

use App\Application\Model\TaskGroup\Action\TaskGroupCreateModel;
use App\Application\Service\TaskGroup\Action\TaskGroupAttachTaskService;
use App\Application\Service\TaskGroup\Action\TaskGroupCreateService;
use App\Application\Service\TaskGroup\Action\TaskGroupDeleteService;
use App\Application\Service\TaskGroup\Action\TaskGroupRemoveTaskService;
use App\Application\Service\TaskGroup\Query\TaskGroupListQueryService;
use App\Application\Service\TaskGroup\Query\TaskGroupQueryService;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/tasks/{taskId}/task-groups', name: 'task_task_groups_', requirements: ['taskId' => '[0-9a-fA-F-]{36}'])]
#[IsGranted('ROLE_USER')]
final class TaskTaskGroupController extends BaseController
{
    public function __construct(
        private readonly TaskGroupListQueryService $listTaskGroups,
        private readonly TaskGroupCreateService $createTaskGroup,
        private readonly TaskGroupAttachTaskService $attachTaskToTaskGroup,
        private readonly TaskGroupQueryService $getTaskGroup,
        private readonly TaskGroupDeleteService $deleteTaskGroup,
        private readonly TaskGroupRemoveTaskService $removeTaskFromTaskGroup,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(string $taskId): JsonResponse
    {
        $taskGroups = $this->listTaskGroups->execute(
            userId: $this->getCurrentUserId(),
            taskId: $taskId,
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
        );

        return $this->json($taskGroup);
    }
}
