<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Asset\AssetUpdateConflictException;
use App\Application\Exception\Asset\UnauthorizedAssetAccessException;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Transaction\TransactionConflictException;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\Utils\Retry\ConflictRetryUtils;

final readonly class AssetUpdateUseCase
{
    private const CONFLICT_RETRIES = 3;

    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private AssetRepositoryInterface $assetRepository,
        private AssetImageLinkInterface $assetImageLink,
        private FileAssignmentService $fileAssignmentService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(
        AssetUpdateModel $model,
        string $userId,
        string $assetId,
        string $accountId,
    ): AssetViewModel {
        try {
            $savedAsset = ConflictRetryUtils::run(
                fn (): AssetModel => $this->executeOnce($model, $userId, $assetId, $accountId),
                retries: self::CONFLICT_RETRIES,
            );
        } catch (TransactionConflictException) {
            throw AssetUpdateConflictException::forAsset($assetId);
        }

        return $this->assetRepository->findView($savedAsset->id, $accountId)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }

    /**
     * One attempt: PREPARE repeated on every retry so the update is applied to
     * the fresh asset, version, and current image link set.
     */
    private function executeOnce(
        AssetUpdateModel $model,
        string $userId,
        string $assetId,
        string $accountId,
    ): AssetModel {
        // PREPARE: no locks, checks on request and immutable facts.
        $asset = $this->assetRepository->findById($assetId, $accountId)
            ?? throw AssetNotFoundException::forResource($assetId);

        if (!$this->assetAccessPolicy->canAccess($asset->ownerId, $userId)) {
            throw UnauthorizedAssetAccessException::create();
        }

        $updated = $asset->withNameAndPrice($model->name, $model->price);

        // Only files not yet linked to the asset are being attached; already
        // linked files may have been uploaded by another user and are kept as is.
        $fileChanges = $this->fileAssignmentService->prepare(
            $this->assetImageLink->listImageFileIds($assetId),
            $model->getFileIds(),
            $userId,
        );

        // TRANSACTION: apply() owns the link diff inside the repeatable
        // closure (a deadlock retry must re-read the current link set and queue
        // FileDetachedEvent for what the replacement actually removed); an
        // optimistic lock conflict rolls this attempt back and the whole
        // attempt is retried by ConflictRetryUtils, then surfaced as 409.
        return $this->transactionManager->run(
            function () use ($updated, $fileChanges): AssetModel {
                $saved = $this->assetRepository->update($updated);
                $this->fileAssignmentService->apply($this->assetImageLink, $saved->id, $fileChanges->newFileIds);

                return $saved;
            },
        );
    }
}
