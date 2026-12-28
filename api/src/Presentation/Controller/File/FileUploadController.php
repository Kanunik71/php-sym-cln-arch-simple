<?php

declare(strict_types=1);

namespace App\Presentation\Controller\File;

use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\UseCase\File\Action\FileUploadConfirmUseCase;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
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
        private readonly FileUploadConfirmUseCase $confirmUpload,
    ) {
    }

    #[Route('', name: 'init', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    #[IsGranted('ROLE_ACCOUNT')]
    public function init(Request $request): JsonResponse
    {
        $ticket = $this->initUpload->execute(
            $this->parse(fn (): FileUploadInitModel => FileUploadInitModel::fromArray($this->requestPayload($request))),
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($ticket, Response::HTTP_CREATED);
    }

    #[Route('/{id}/complete', name: 'complete', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    #[IsGranted('ROLE_ACCOUNT')]
    public function complete(string $id): JsonResponse
    {
        $file = $this->confirmUpload->execute(
            uploadId: $id,
            userId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($file, Response::HTTP_CREATED);
    }
}
