<?php

declare(strict_types=1);

namespace App\Presentation\Controller\Asset;

use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Common\PaginationModel;
use App\Application\UseCase\Asset\Action\AssetCreateUseCase;
use App\Application\UseCase\Asset\Action\AssetDeleteUseCase;
use App\Application\UseCase\Asset\Action\AssetUpdateUseCase;
use App\Application\UseCase\Asset\Query\AssetListQueryUseCase;
use App\Application\UseCase\Asset\Query\AssetQueryUseCase;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/assets', name: 'assets_')]
#[IsGranted('ROLE_USER')]
#[IsGranted('ROLE_ACCOUNT')]
final class AssetController extends BaseController
{
    public function __construct(
        private readonly AssetListQueryUseCase $listAssets,
        private readonly AssetCreateUseCase $createAsset,
        private readonly AssetQueryUseCase $getAsset,
        private readonly AssetUpdateUseCase $updateAsset,
        private readonly AssetDeleteUseCase $deleteAsset,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = $this->listAssets->execute(
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
            pagination: $this->parse(fn () => PaginationModel::fromArray($request->query->all())),
        );

        return $this->json($page);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $asset = $this->createAsset->execute(
            $this->parse(fn () => AssetCreateModel::fromArray($this->requestPayload($request))),
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($asset, Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'get', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function get(string $id): JsonResponse
    {
        $asset = $this->getAsset->execute(
            userId: $this->getCurrentUserId(),
            assetId: $id,
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($asset);
    }

    #[Route('/{id}', name: 'update', methods: ['PUT'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $asset = $this->updateAsset->execute(
            $this->parse(fn () => AssetUpdateModel::fromArray($this->requestPayload($request))),
            userId: $this->getCurrentUserId(),
            assetId: $id,
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($asset);
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->deleteAsset->execute(
            userId: $this->getCurrentUserId(),
            assetId: $id,
            accountId: $this->getCurrentAccountId(),
        );

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
