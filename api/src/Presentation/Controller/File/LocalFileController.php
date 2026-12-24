<?php

declare(strict_types=1);

namespace App\Presentation\Controller\File;

use App\Application\UseCase\File\Action\FileUploadLocalReceiveUseCase;
use App\Application\UseCase\File\Query\FileDownloadQueryUseCase;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Local-mode HTTP surface: emulates direct-to-storage upload and download by
 * serving signed URLs issued by the local ticket/URL providers.
 */
#[Route('/api/files', name: 'files_')]
final class LocalFileController extends BaseController
{
    public function __construct(
        private readonly FileUploadLocalReceiveUseCase $receiveLocalUpload,
        private readonly FileDownloadQueryUseCase $downloadFile,
    ) {
    }

    #[Route('/uploads/{id}', name: 'uploads_local_upload', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['PUT'])]
    public function upload(string $id, Request $request): JsonResponse
    {
        $this->receiveLocalUpload->execute(
            uploadId: $id,
            expiresAt: $request->query->has('exp') ? $request->query->getString('exp') : null,
            signature: $request->query->has('sig') ? $request->query->getString('sig') : null,
            contents: $request->getContent(true),
        );

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/{id}/download', name: 'download', requirements: ['id' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function download(string $id, Request $request): Response
    {
        $download = $this->downloadFile->execute(
            fileId: $id,
            expiresAt: $request->query->getString('exp'),
            signature: $request->query->getString('sig'),
        );

        $stream = $download->stream;

        return new StreamedResponse(
            function () use ($stream): void {
                fpassthru($stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
            },
            Response::HTTP_OK,
            [
                'Content-Type' => $download->mimeType,
                'Content-Disposition' => $this->inlineContentDisposition($download->originalName),
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    private function inlineContentDisposition(string $originalName): string
    {
        $safeName = str_replace(['/', '\\', "\r", "\n", "\0"], '_', $originalName);
        $fallback = preg_replace('/[^\x20-\x7E]/', '_', $safeName) ?? 'file';
        $fallback = str_replace(['%', '"'], '_', $fallback);
        if ($fallback === '') {
            $fallback = 'file';
        }

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $safeName, $fallback);
    }
}
