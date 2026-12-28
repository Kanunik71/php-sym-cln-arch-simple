<?php

declare(strict_types=1);

namespace App\Tests\Integration\Task;

use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\TaskGroup\Action\TaskGroupCreateModel;
use App\Shared\Utils\UidUtils;
use App\Tests\AuthenticatedWebTestCase;
use Symfony\Component\HttpFoundation\Response;

/** Presentation: HTTP status + error codeId. Use-case — Application Command/Query + TestBed. */
final class TaskTaskGroupControllerTest extends AuthenticatedWebTestCase
{
    public function testGetTaskGroupReturnsOk(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createFinishedTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature', 60);
        $group = $this->bed->createTaskGroupForTask($this->demoAccountId(), $task->getId(), $this->demoUser->getId(), 'Release 1.0');

        $this->client->request(
            'GET',
            '/api/tasks/'.$task->getId().'/task-groups/'.$group->getId(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testGetTaskGroupWithTaskFromAnotherAccountReturnsNotFound(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($this->demoAccountId(), $task->getId(), $this->demoUser->getId(), 'Release 1.0');
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $foreignTask = $this->bed->createTask($otherAccountId, $this->demoUser->getId(), 'Foreign feature');

        $this->client->request(
            'GET',
            '/api/tasks/'.$foreignTask->getId().'/task-groups/'.$group->getId(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testListTaskGroupsReturnsOk(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $this->bed->createTaskGroupForTask($this->demoAccountId(), $task->getId(), $this->demoUser->getId(), 'Release 1.0');

        $this->client->request(
            'GET',
            '/api/tasks/'.$task->getId().'/task-groups',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testTaskTaskGroupsRequireAuthentication(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request('GET', '/api/tasks/'.UidUtils::nil().'/task-groups');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    public function testCreateTaskGroupReturnsCreated(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');

        $this->requestJson(
            $this->client,
            'POST',
            '/api/tasks/'.$task->getId().'/task-groups',
            (new TaskGroupCreateModel(name: 'Release 1.0'))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
    }

    public function testCreateTaskGroupForUnknownTaskReturnsNotFound(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/tasks/'.UidUtils::nil().'/task-groups',
            (new TaskGroupCreateModel(name: 'Release 1.0'))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateTaskGroupForTaskFromAnotherAccountReturnsNotFound(): void
    {
        $this->createAuthenticatedClient();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $foreignTask = $this->bed->createTask($otherAccountId, $this->demoUser->getId(), 'Foreign task');

        $this->requestJson(
            $this->client,
            'POST',
            '/api/tasks/'.$foreignTask->getId().'/task-groups',
            (new TaskGroupCreateModel(name: 'Release 1.0'))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateTaskGroupWithTooManyTaskIdsReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');

        $this->requestJson(
            $this->client,
            'POST',
            '/api/tasks/'.$task->getId().'/task-groups',
            [
                ...(new TaskGroupCreateModel(name: 'Release 1.0'))->toArray(),
                'taskIds' => self::uniqueIds(TaskGroupCreateModel::MAX_TASK_IDS + 1),
            ],
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testAttachTaskGroupReturnsOk(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $otherTask = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Other feature');
        $group = $this->bed->createTaskGroupForTask($this->demoAccountId(), $otherTask->getId(), $this->demoUser->getId(), 'Release 1.0');

        $this->client->request(
            'POST',
            '/api/tasks/'.$task->getId().'/task-groups/'.$group->getId().'/attach',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testAttachTaskFromAnotherAccountReturnsNotFound(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($this->demoAccountId(), $task->getId(), $this->demoUser->getId(), 'Release 1.0');
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $foreignTask = $this->bed->createTask($otherAccountId, $this->demoUser->getId(), 'Foreign feature');

        $this->client->request(
            'POST',
            '/api/tasks/'.$foreignTask->getId().'/task-groups/'.$group->getId().'/attach',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testAttachTaskGroupReturnsForbiddenForNonOwner(): void
    {
        $this->createAuthenticatedClient(email: 'owner@example.com');
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $otherTask = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Other feature');
        $group = $this->bed->createTaskGroupForTask($this->demoAccountId(), $otherTask->getId(), $this->demoUser->getId(), 'Release 1.0');

        $other = $this->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($this->demoAccountId(), $other->getId());
        $otherToken = $this->loginAs('other@example.com', accountId: $this->demoAccountId());

        $this->client->request(
            'POST',
            '/api/tasks/'.$task->getId().'/task-groups/'.$group->getId().'/attach',
            server: $this->authorizedServer($otherToken),
        );

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        $this->assertSame(
            ErrorCodeEnum::UnauthorizedTaskGroupAccess,
            $this->decodeErrorModel($this->client)->codeId,
        );
    }

    public function testDeleteTaskGroupReturnsForbiddenForNonOwner(): void
    {
        $this->createAuthenticatedClient(email: 'owner@example.com');
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($this->demoAccountId(), $task->getId(), $this->demoUser->getId(), 'Release 1.0');

        $other = $this->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($this->demoAccountId(), $other->getId());
        $otherToken = $this->loginAs('other@example.com', accountId: $this->demoAccountId());

        $this->client->request(
            'DELETE',
            '/api/tasks/'.$task->getId().'/task-groups/'.$group->getId(),
            server: $this->authorizedServer($otherToken),
        );

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        $this->assertSame(
            ErrorCodeEnum::UnauthorizedTaskGroupAccess,
            $this->decodeErrorModel($this->client)->codeId,
        );
    }

    public function testDeleteTaskGroupFromAnotherAccountReturnsNotFound(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $foreignTask = $this->bed->createTask($otherAccountId, $this->demoUser->getId(), 'Foreign feature');
        $foreignGroup = $this->bed->createTaskGroupForTask($otherAccountId, $foreignTask->getId(), $this->demoUser->getId(), 'Foreign group');

        $this->client->request(
            'DELETE',
            '/api/tasks/'.$task->getId().'/task-groups/'.$foreignGroup->getId(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskGroupNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testRemoveTaskFromTaskGroupReturnsForbiddenForNonOwner(): void
    {
        $this->createAuthenticatedClient(email: 'owner@example.com');
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($this->demoAccountId(), $task->getId(), $this->demoUser->getId(), 'Release 1.0');

        $other = $this->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($this->demoAccountId(), $other->getId());
        $otherToken = $this->loginAs('other@example.com', accountId: $this->demoAccountId());

        $this->client->request(
            'DELETE',
            '/api/tasks/'.$task->getId().'/task-groups/'.$group->getId().'/tasks/'.$task->getId(),
            server: $this->authorizedServer($otherToken),
        );

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        $this->assertSame(
            ErrorCodeEnum::UnauthorizedTaskGroupAccess,
            $this->decodeErrorModel($this->client)->codeId,
        );
    }

    public function testDeleteTaskGroupReturnsNoContent(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $group = $this->bed->createTaskGroupForTask($this->demoAccountId(), $task->getId(), $this->demoUser->getId(), 'Release 1.0');

        $this->client->request(
            'DELETE',
            '/api/tasks/'.$task->getId().'/task-groups/'.$group->getId(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());

        $this->client->request(
            'GET',
            '/api/tasks/'.$task->getId().'/task-groups/'.$group->getId(),
            server: $this->demoAuthorizedServer(),
        );
        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskGroupNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    /** @return list<string> */
    private static function uniqueIds(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = UidUtils::generateString();
        }

        return $ids;
    }
}
