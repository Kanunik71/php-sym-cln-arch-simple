<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Asset\AssetAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Task\Lifecycle\TaskReferenceService;

final readonly class AssetAttachToTaskService
{
    public function __construct(
        private AssetAccessPolicy $assetAccessPolicy,
        private TaskReferenceService $taskReferenceService,
        private AssetRepositoryInterface $assetRepository,
        private AssetTaskLinkInterface $assetTaskLink,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(string $userId, string $taskId, string $assetId): AssetViewModel
    {
        $this->transactionManager->run(
            function () use ($userId, $taskId, $assetId): void {
                $this->taskReferenceService->lockForUpdateAndAssertAccessible([$taskId], $taskId, $userId);

                $asset = $this->assetRepository->lockForKeyShareByIds([$assetId])[$assetId]
                    ?? throw AssetNotFoundException::forResource($assetId);
                $this->assetAccessPolicy->assertUserCanAccess($asset, $userId);

                $this->assetTaskLink->attach($asset->id, $taskId);
            },
        );

        return $this->assetRepository->findView($assetId)
            ?? throw AssetNotFoundException::afterGet($assetId);
    }
}
