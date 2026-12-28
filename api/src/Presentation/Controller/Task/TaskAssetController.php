<?php

declare(strict_types=1);

namespace App\Presentation\Controller\Task;

use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\UseCase\Asset\Action\AssetAttachToTaskUseCase;
use App\Application\UseCase\Asset\Action\AssetCreateUseCase;
use App\Application\UseCase\Asset\Action\AssetDetachFromTaskUseCase;
use App\Application\UseCase\Asset\Query\AssetListTaskQueryUseCase;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/tasks/{taskId}/assets', name: 'task_assets_', requirements: ['taskId' => '[0-9a-fA-F-]{36}'])]
#[IsGranted('ROLE_USER')]
#[IsGranted('ROLE_ACCOUNT')]
final class TaskAssetController extends BaseController
{
    public function __construct(
        private readonly AssetListTaskQueryUseCase $listTaskAssets,
        private readonly AssetCreateUseCase $createAsset,
        private readonly AssetAttachToTaskUseCase $attachAsset,
        private readonly AssetDetachFromTaskUseCase $detachAsset,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(string $taskId): JsonResponse
    {
        $assets = $this->listTaskAssets->execute(
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
            taskId: $taskId,
        );

        return $this->json($assets);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(string $taskId, Request $request): JsonResponse
    {
        $asset = $this->createAsset->execute(
            $this->parse(fn () => AssetCreateModel::fromArray($this->requestPayload($request))),
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
            taskId: $taskId,
        );

        return $this->json($asset, Response::HTTP_CREATED);
    }

    #[Route('/{id}/attach', name: 'attach', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function attach(string $taskId, string $id): JsonResponse
    {
        $this->attachAsset->execute(
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
            taskId: $taskId,
            assetId: $id,
        );

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/{id}', name: 'detach', methods: ['DELETE'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function detach(string $taskId, string $id): JsonResponse
    {
        $this->detachAsset->execute(
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
            taskId: $taskId,
            assetId: $id,
        );

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
