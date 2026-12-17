<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\File\FileModel;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Policy\File\AttachFilePolicy;
use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\ValueObject\Common\MoneyVo;

final readonly class AssetUpdateService
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private AttachFilePolicy $attachFilePolicy,
        private AssetRepositoryInterface $assetRepository,
        private AssetImageLinkInterface $assetImageLink,
        private FileRepositoryInterface $fileRepository,
        private OutboxRepositoryInterface $outboxRepository,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(AssetUpdateModel $model, string $userId, string $assetId): AssetViewModel
    {
        $savedAsset = $this->transactionManager->run(
            function () use ($model, $userId, $assetId): AssetModel {
                // --- asset: lock + exists + access check ---
                $asset = $this->assetRepository->lockForUpdateByIds([$assetId])[$assetId]
                    ?? throw AssetNotFoundException::forResource($assetId);

                $this->assetAccessPolicy->assertUserCanAccess($asset, $userId);

                // --- files: lock + exists + attach policy + reference check ---
                $oldFileIds = $this->assetRepository->listImageFileIds($asset->id);
                $newFileIds = $model->imageFileIds;
                $toAdd = array_values(array_diff($newFileIds, $oldFileIds));
                $toRemove = array_values(array_diff($oldFileIds, $newFileIds));

                $filesById = [];

                if ($toAdd !== [] || $toRemove !== []) {
                    $filesById = $this->fileRepository->lockForUpdateByIds(
                        array_values(array_unique([...$toAdd, ...$toRemove])),
                    );
                }

                /** @var array<string, FileModel> $filesToPromote */
                $filesToPromote = [];

                foreach ($toAdd as $fileId) {
                    $file = $filesById[$fileId] ?? throw FileNotFoundException::forPayload($fileId);
                    $this->attachFilePolicy->assertCanAttach($file, $userId);
                    $filesToPromote[$fileId] = $file;
                }

                /** @var array<string, FileModel> $filesToDelete */
                $filesToDelete = [];

                foreach ($toRemove as $fileId) {
                    $file = $filesById[$fileId] ?? null;

                    if ($file === null) {
                        continue;
                    }

                    if ($this->fileRepository->isReferenced($fileId, excludeAssetId: $asset->id)) {
                        continue;
                    }

                    $filesToDelete[$fileId] = $file;
                }

                // --- mutations ---
                $updated = $asset->withNameAndPrice($model->name, new MoneyVo($model->price));
                $saved = $this->assetRepository->save($updated);
                $this->assetImageLink->replace($saved->id, $newFileIds);

                foreach ($filesToPromote as $file) {
                    if ($file->isTemporary()) {
                        $this->fileRepository->save($file->promotedToPermanent());
                    }
                }

                foreach ($filesToDelete as $file) {
                    $this->fileRepository->delete($file);
                    $this->outboxRepository->addStoragePurge($file->storageKey);
                }

                return $saved;
            },
        );

        return $this->assetRepository->findView($savedAsset->id)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }
}
