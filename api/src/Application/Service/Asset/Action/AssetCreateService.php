<?php

declare(strict_types=1);

namespace App\Application\Service\Asset\Action;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\File\FileStorageChangesModel;
use App\Application\Model\File\FileStorageMoveModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\ValueObject\Common\MoneyVo;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use LogicException;

final readonly class AssetCreateService
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private AssetRepositoryInterface $assetRepository,
        private AssetTaskLinkInterface $assetTaskLink,
        private FileLifecycleService $fileLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(AssetCreateModel $model, string $userId, ?string $taskId = null): AssetViewModel
    {
        if ($taskId !== null) {
            return $this->createForTask($model, $userId, $taskId);
        }

        return $this->createWithoutTask($model, $userId);
    }

    private function createWithoutTask(AssetCreateModel $model, string $userId): AssetViewModel
    {
        foreach ($model->taskIds as $relatedTaskId) {
            $task = $this->taskRepository->findById($relatedTaskId) ?? throw TaskNotFoundException::forPayload($relatedTaskId);
            $this->taskAccessPolicy->assertUserCanAccess($this->taskRepository->listUsers($task->id), $userId);
        }

        return $this->process($model, $model->taskIds, $model->imageFileIds, $userId);
    }

    private function createForTask(AssetCreateModel $model, string $userId, string $taskId): AssetViewModel
    {
        $task = $this->taskRepository->findById($taskId) ?? throw TaskNotFoundException::forResource($taskId);

        $this->taskAccessPolicy->assertUserCanAccess($this->taskRepository->listUsers($task->id), $userId);

        return $this->process($model, [$taskId], $model->imageFileIds, $userId);
    }

    /**
     * @param list<string> $taskIds
     * @param list<string> $imageFileIds
     */
    private function process(
        AssetCreateModel $model,
        array $taskIds,
        array $imageFileIds,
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

        $this->fileLifecycleService->assertFilesExist($imageFileIds);

        /** @var array{0: AssetModel, 1: list<FileStorageMoveModel>} $result */
        $result = $this->transactionManager->run(
            function () use ($asset, $taskIds, $imageFileIds, $userId): array {
                $saved = $this->assetRepository->save($asset, imageFileIds: $imageFileIds);
                $this->assetTaskLink->replace($saved->id, $taskIds);
                $moves = $this->fileLifecycleService->attachFiles($imageFileIds, $userId);

                return [$saved, $moves];
            },
        );
        [$savedAsset, $moves] = $result;

        $this->fileLifecycleService->applyChanges(new FileStorageChangesModel(moves: $moves));

        return $this->assetRepository->findView($savedAsset->id)
            ?? throw new LogicException(sprintf('Asset "%s" not found after save.', $savedAsset->id));
    }
}
