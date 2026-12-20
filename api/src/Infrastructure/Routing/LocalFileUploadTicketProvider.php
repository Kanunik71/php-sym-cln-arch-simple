<?php

declare(strict_types=1);

namespace App\Infrastructure\Routing;

use App\Application\Model\File\FileUploadModel;
use App\Application\Model\File\Read\FileUploadTicketModel;
use App\Application\Port\File\FileUploadTicketProviderInterface;
use App\Shared\Utils\DateUtils;
use DateTimeImmutable;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class LocalFileUploadTicketProvider implements FileUploadTicketProviderInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private FileUploadSignature $signature,
    ) {
    }

    public function createUploadTicket(FileUploadModel $upload, DateTimeImmutable $expiresAt): FileUploadTicketModel
    {
        $timestamp = $expiresAt->getTimestamp();

        $url = $this->urlGenerator->generate(
            'files_uploads_local_upload',
            [
                'id' => $upload->id,
                'exp' => $timestamp,
                'sig' => $this->signature->sign($upload->id, $timestamp),
            ],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );

        return new FileUploadTicketModel(
            uploadId: $upload->id,
            key: $upload->stagingKey,
            url: $url,
            method: 'PUT',
            headers: ['Content-Type' => $upload->mimeType],
            expiresAt: DateUtils::toAtom($expiresAt),
        );
    }

    public function matches(string $uploadId, ?string $expiresAt, ?string $signature): bool
    {
        return $this->signature->matches($uploadId, $expiresAt, $signature);
    }
}
