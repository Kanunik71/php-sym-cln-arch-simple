<?php

declare(strict_types=1);

namespace App\Presentation\Controller\Account;

use App\Application\Model\Account\Action\AccountCreateModel;
use App\Application\Model\Account\Action\AccountMemberAddModel;
use App\Application\Model\Account\Action\AccountUpdateModel;
use App\Application\UseCase\Account\Action\AccountCreateUseCase;
use App\Application\UseCase\Account\Action\AccountDeleteUseCase;
use App\Application\UseCase\Account\Action\AccountMemberAddUseCase;
use App\Application\UseCase\Account\Action\AccountMemberRemoveUseCase;
use App\Application\UseCase\Account\Action\AccountUpdateUseCase;
use App\Application\UseCase\Account\Query\AccountListQueryUseCase;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/accounts', name: 'accounts_')]
#[IsGranted('ROLE_USER')]
final class AccountController extends BaseController
{
    public function __construct(
        private readonly AccountListQueryUseCase $listAccounts,
        private readonly AccountCreateUseCase $createAccount,
        private readonly AccountUpdateUseCase $updateAccount,
        private readonly AccountDeleteUseCase $deleteAccount,
        private readonly AccountMemberAddUseCase $addMember,
        private readonly AccountMemberRemoveUseCase $removeMember,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->json($this->listAccounts->execute($this->getCurrentUserId()));
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $model = $this->parse(fn () => AccountCreateModel::fromArray($this->requestPayload($request)));
        $account = $this->createAccount->execute($model, $this->getCurrentUserId());

        return $this->json($account, Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['PUT'])]
    #[IsGranted('ROLE_ACCOUNT')]
    public function update(string $id, Request $request): JsonResponse
    {
        $model = $this->parse(fn () => AccountUpdateModel::fromArray($this->requestPayload($request)));
        $account = $this->updateAccount->execute($model, accountId: $id, currentUserId: $this->getCurrentUserId());

        return $this->json($account);
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['DELETE'])]
    #[IsGranted('ROLE_ACCOUNT')]
    public function delete(string $id): JsonResponse
    {
        $this->deleteAccount->execute(accountId: $id, currentUserId: $this->getCurrentUserId());

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/{id}/members', name: 'member_add', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    #[IsGranted('ROLE_ACCOUNT')]
    public function addMember(string $id, Request $request): JsonResponse
    {
        $model = $this->parse(fn () => AccountMemberAddModel::fromArray($this->requestPayload($request)));
        $member = $this->addMember->execute($model, accountId: $id, currentUserId: $this->getCurrentUserId());

        return $this->json($member, Response::HTTP_CREATED);
    }

    #[Route(
        '/{id}/members/{userId}',
        name: 'member_remove',
        requirements: ['id' => '[0-9a-fA-F-]{36}', 'userId' => '[0-9a-fA-F-]{36}'],
        methods: ['DELETE'],
    )]
    #[IsGranted('ROLE_ACCOUNT')]
    public function removeMember(string $id, string $userId): JsonResponse
    {
        $this->removeMember->execute(accountId: $id, targetUserId: $userId, currentUserId: $this->getCurrentUserId());

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
