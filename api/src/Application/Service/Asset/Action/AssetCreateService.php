<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\Service\Task\Lifecycle\TaskReferenceService;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

final readonly class AssetCreateService
{
    public function __construct(
        private TaskReferenceService $taskReferenceService,
        private AssetRepositoryInterface $assetRepository,
        private AssetTaskLinkInterface $assetTaskLink,
        private FileLifecycleService $fileLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(AssetCreateModel $model, string $userId, ?string $taskId = null): AssetViewModel
    {
        $taskIds = $taskId === null ? $model->taskIds : [$taskId];

        return $this->process($model, $taskIds, $taskId, $userId);
    }

    /**
     * @param list<string> $taskIds
     */
    private function process(
        AssetCreateModel $model,
        array $taskIds,
        ?string $routeTaskId,
        string $userId,
    ): AssetViewModel {
        $now = new DateTimeImmutable();
        $asset = new AssetModel(
            id: UidUtils::generateString(),
            name: $model->name,
            price: new MoneyVo($model->price),
            type: $model->type,
            ownerId: $userId,
            createdAt: $now,
            updatedAt: $now,
        );

        $savedAsset = $this->transactionManager->run(
            function () use ($asset, $taskIds, $model, $routeTaskId, $userId): AssetModel {
                $this->taskReferenceService->lockForUpdateAndAssertAccessible($taskIds, $routeTaskId, $userId);
                $this->fileLifecycleService->promoteAttachedFiles($model->imageFileIds, $userId);

                $saved = $this->assetRepository->save($asset, imageFileIds: $model->imageFileIds);
                $this->assetTaskLink->replace($saved->id, $taskIds);

                return $saved;
            },
        );

        return $this->assetRepository->findView($savedAsset->id)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }
}
