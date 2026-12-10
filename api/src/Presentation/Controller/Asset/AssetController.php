<?php

declare(strict_types=1);

namespace App\Presentation\Controller\Asset;

use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Common\PaginationModel;
use App\Application\Service\Asset\Action\AssetCreateService;
use App\Application\Service\Asset\Action\AssetDeleteService;
use App\Application\Service\Asset\Action\AssetUpdateService;
use App\Application\Service\Asset\Query\AssetListQueryService;
use App\Application\Service\Asset\Query\AssetQueryService;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/assets', name: 'assets_')]
#[IsGranted('ROLE_USER')]
final class AssetController extends BaseController
{
    public function __construct(
        private readonly AssetListQueryService $listAssets,
        private readonly AssetCreateService $createAsset,
        private readonly AssetQueryService $getAsset,
        private readonly AssetUpdateService $updateAsset,
        private readonly AssetDeleteService $deleteAsset,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $page = $this->listAssets->execute(
            userId: $this->getCurrentUserId(),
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
        );

        return $this->json($asset, Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'get', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function get(string $id): JsonResponse
    {
        $asset = $this->getAsset->execute(
            userId: $this->getCurrentUserId(),
            assetId: $id,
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
        );

        return $this->json($asset);
    }

    #[Route('/{id}', name: 'delete', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $this->deleteAsset->execute(
            userId: $this->getCurrentUserId(),
            assetId: $id,
        );

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }
}
