<?php

declare(strict_types=1);

namespace App\Presentation\Controller\File;

use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\UseCase\File\Action\FileUploadConfirmUseCase;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Application\UseCase\File\Action\FileUploadLocalReceiveUseCase;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/files/uploads', name: 'files_uploads_')]
final class FileUploadController extends BaseController
{
    public function __construct(
        private readonly FileUploadInitUseCase $initUpload,
        private readonly FileUploadLocalReceiveUseCase $receiveLocalUpload,
        private readonly FileUploadConfirmUseCase $confirmUpload,
    ) {
    }

    #[Route('', name: 'init', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function init(Request $request): JsonResponse
    {
        $ticket = $this->initUpload->execute(
            $this->parse(fn (): FileUploadInitModel => FileUploadInitModel::fromArray($this->requestPayload($request))),
            $this->getCurrentUserId(),
        );

        return $this->json($ticket, Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'local_upload', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['PUT'])]
    public function localUpload(string $id, Request $request): JsonResponse
    {
        $this->receiveLocalUpload->execute(
            uploadId: $id,
            expiresAt: $request->query->has('exp') ? $request->query->getString('exp') : null,
            signature: $request->query->has('sig') ? $request->query->getString('sig') : null,
            contents: $request->getContent(true),
        );

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/{id}/complete', name: 'complete', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function complete(string $id): JsonResponse
    {
        $file = $this->confirmUpload->execute($id, $this->getCurrentUserId());

        return $this->json($file, Response::HTTP_CREATED);
    }
}
