<?php

declare(strict_types=1);

namespace App\Tests\Integration\TaskGroup;

use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Model\TaskGroup\Action\TaskGroupCreateModel;
use App\Application\Model\TaskGroup\Read\TaskGroupSummaryModel;
use App\Application\Model\TaskGroup\Read\TaskGroupViewModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Shared\Utils\UidUtils;
use App\Tests\AuthenticatedWebTestCase;
use App\Tests\Support\TestBed;
use Symfony\Component\HttpFoundation\Response;

/** Presentation: HTTP status + error codeId. Use-case - Application Command/Query + TestBed. */
final class TaskGroupControllerTest extends AuthenticatedWebTestCase
{
    public function testCreateTaskGroupReturnsCreated(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');

        $this->requestJson(
            $this->client,
            'POST',
            '/api/task-groups',
            (new TaskGroupCreateModel(
                name: 'Release 1.0',
                taskIds: [$task->getId()],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
    }

    public function testCreateTaskGroupWithUnknownTaskReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/task-groups',
            (new TaskGroupCreateModel(
                name: 'Release 1.0',
                taskIds: [UidUtils::nil()],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateTaskGroupWithTaskFromAnotherAccountReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $foreignTask = $this->bed->createTask($otherAccountId, $this->demoUser->getId(), 'Foreign task');

        $this->requestJson(
            $this->client,
            'POST',
            '/api/task-groups',
            (new TaskGroupCreateModel(
                name: 'Release 1.0',
                taskIds: [$foreignTask->getId()],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::TaskNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateTaskGroupWithForeignTaskReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();
        $otherUser = $this->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($this->demoAccountId(), $otherUser->getId());
        $foreignTask = $this->bed->createTask(
            $this->demoAccountId(),
            $otherUser->getId(),
            'Foreign task',
            users: [TaskUserModel::create($otherUser->getId(), TaskUserStatusEnum::Active)],
        );

        $this->requestJson(
            $this->client,
            'POST',
            '/api/task-groups',
            (new TaskGroupCreateModel(
                name: 'Release 1.0',
                taskIds: [$foreignTask->getId()],
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UnauthorizedTaskAccess, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testSummaryReturnsOk(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createActiveTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $this->bed->createTaskGroupForTask($this->demoAccountId(), $task->getId(), $this->demoUser->getId(), 'Release 1.0');

        $this->client->request('GET', '/api/task-groups/summary', server: $this->demoAuthorizedServer());

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testSummaryIsScopedToCurrentAccount(): void
    {
        $this->createAuthenticatedClient();
        $otherUser = $this->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($this->demoAccountId(), $otherUser->getId());
        $this->bed->createTaskGroup($this->demoAccountId(), $otherUser->getId(), 'Shared account group');
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $this->bed->createTaskGroup($otherAccountId, $this->demoUser->getId(), 'Foreign account group');

        $this->client->request('GET', '/api/task-groups/summary', server: $this->demoAuthorizedServer());

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $items = $this->decodeModelList($this->client, TaskGroupSummaryModel::class);
        self::assertCount(1, $items);
        self::assertSame('Shared account group', $items[0]->name);
    }

    public function testCannotAccessTaskGroupOfAnotherAccount(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other account');
        $foreignTask = $this->bed->createTask($otherAccountId, $this->demoUser->getId(), 'Foreign feature');
        $foreignGroup = $this->bed->createTaskGroupForTask($otherAccountId, $foreignTask->getId(), $this->demoUser->getId(), 'Foreign group');

        $this->client->request(
            'GET',
            '/api/tasks/'.$task->getId().'/task-groups/'.$foreignGroup->getId(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::TaskGroupNotFound, $this->decodeErrorModel($this->client)->codeId);

        $this->client->request(
            'DELETE',
            '/api/tasks/'.$task->getId().'/task-groups/'.$foreignGroup->getId(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::TaskGroupNotFound, $this->decodeErrorModel($this->client)->codeId);

        $this->client->request(
            'POST',
            '/api/tasks/'.$task->getId().'/task-groups/'.$foreignGroup->getId().'/attach',
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::TaskGroupNotFound, $this->decodeErrorModel($this->client)->codeId);

        $this->client->request(
            'DELETE',
            '/api/tasks/'.$task->getId().'/task-groups/'.$foreignGroup->getId().'/tasks/'.$task->getId(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::TaskGroupNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testTaskGroupsRequireAuthentication(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request('POST', '/api/task-groups');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    public function testTaskGroupsRequireSelectedAccount(): void
    {
        $this->createAuthenticatedClient();
        $accountless = $this->createUser('accountless@example.com', TestBed::DEMO_PASSWORD);

        $this->requestRawJson($this->client, 'POST', '/api/auth/login', [
            'email' => $accountless->getEmail()->toString(),
            'password' => TestBed::DEMO_PASSWORD,
        ]);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $token = $this->decodeModel($this->client, UserLoginSuccessModel::class)->token;

        $this->client->request('GET', '/api/task-groups/summary', server: $this->authorizedServer($token));

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateTaskGroupWithTooManyTaskIdsReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/task-groups',
            [
                ...(new TaskGroupCreateModel(name: 'Release 1.0'))->toArray(),
                'taskIds' => self::uniqueIds(TaskGroupCreateModel::MAX_TASK_IDS + 1),
            ],
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testCreateTaskGroupWithDuplicateTaskIdsWithinLimitReturnsCreated(): void
    {
        $this->createAuthenticatedClient();
        $task = $this->bed->createTask($this->demoAccountId(), $this->demoUser->getId(), 'Build feature');

        $this->requestJson(
            $this->client,
            'POST',
            '/api/task-groups',
            [
                ...(new TaskGroupCreateModel(name: 'Release 1.0'))->toArray(),
                'taskIds' => array_fill(0, TaskGroupCreateModel::MAX_TASK_IDS + 1, $task->getId()),
            ],
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        $group = $this->decodeModel($this->client, TaskGroupViewModel::class);
        self::assertTrue($this->bed->taskGroupTaskLink()->contains($group->id, $task->getId()));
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
