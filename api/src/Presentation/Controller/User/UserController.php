<?php

declare(strict_types=1);

namespace App\Presentation\Controller\User;

use App\Application\Model\Common\PaginationModel;
use App\Application\Model\User\Action\UserSearchModel;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\UseCase\User\Action\UserDeleteUseCase;
use App\Application\UseCase\User\Action\UserUpdateUseCase;
use App\Application\UseCase\User\Query\UserListQueryUseCase;
use App\Application\UseCase\User\Query\UserQueryUseCase;
use App\Application\UseCase\User\Query\UserSearchMetaQueryUseCase;
use App\Application\UseCase\User\Query\UserSearchQueryUseCase;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/users', name: 'users_')]
#[IsGranted('ROLE_USER')]
#[IsGranted('ROLE_ACCOUNT')]
final class UserController extends BaseController
{
    public function __construct(
        private readonly UserListQueryUseCase $listUsers,
        private readonly UserSearchQueryUseCase $searchUsers,
        private readonly UserSearchMetaQueryUseCase $searchUsersMeta,
        private readonly UserQueryUseCase $getUser,
        private readonly UserUpdateUseCase $updateUser,
        private readonly UserDeleteUseCase $deleteUser,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = $this->listUsers->execute(
            $this->parse(fn () => PaginationModel::fromArray($request->query->all())),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($page);
    }

    #[Route('/query', name: 'query', methods: ['GET'])]
    public function query(Request $request): JsonResponse
    {
        $page = $this->searchUsers->execute(
            $this->parse(fn () => UserSearchModel::fromArray($request->query->all())),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($page);
    }

    #[Route('/query/meta', name: 'query_meta', methods: ['GET'])]
    public function queryMeta(): JsonResponse
    {
        $meta = $this->searchUsersMeta->execute();

        return $this->json($meta);
    }

    #[Route('/{id}', name: 'get', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function get(string $id): JsonResponse
    {
        $user = $this->getUser->execute(userId: $id, accountId: $this->getCurrentAccountId());

        return $this->json($user);
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['PUT'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $model = $this->parse(fn () => UserUpdateModel::fromArray($this->requestPayload($request)));

        $user = $this->updateUser->execute(
            $model,
            userId: $id,
            currentUserId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($user);
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->deleteUser->execute(
            userId: $id,
            currentUserId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
