<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Exception\ValidationException;
use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\Model\File\FileUploadModel;
use App\Application\Model\File\Read\FileUploadTicketModel;
use App\Application\Policy\File\UploadFilePolicy;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\Port\File\FileUploadTicketProviderInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Shared\Utils\DateUtils;
use DateTimeImmutable;

final readonly class FileUploadInitUseCase
{
    public function __construct(
        private UploadFilePolicy $uploadFilePolicy,
        private FileUploadRepositoryInterface $uploadRepository,
        private FileUploadTicketProviderInterface $ticketProvider,
        private TransactionManagerInterface $transactionManager,
        private int $uploadUrlTtlSeconds = 900,
    ) {
    }

    public function execute(FileUploadInitModel $model, string $userId, string $accountId): FileUploadTicketModel
    {
        $uploadError = $this->uploadFilePolicy->validate($model->mimeType, $model->sizeBytes);
        if ($uploadError !== null) {
            throw new ValidationException($uploadError);
        }

        $expiresAt = DateUtils::addSeconds(new DateTimeImmutable(), $this->uploadUrlTtlSeconds);
        $upload = $this->transactionManager->run(fn (): FileUploadModel => $this->uploadRepository->save(
            FileUploadModel::createPending(
                accountId: $accountId,
                ownerId: $userId,
                originalName: $model->originalName,
                mimeType: $model->mimeType,
                sizeBytes: $model->sizeBytes,
                expiresAt: $expiresAt,
            ),
        ));

        return $this->ticketProvider->createUploadTicket($upload, $expiresAt);
    }
}
