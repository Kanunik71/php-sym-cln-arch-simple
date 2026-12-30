<?php

declare(strict_types=1);

namespace App\Application\UseCase\Asset\Action;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\Task\UnauthorizedTaskAccessException;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\AssetModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Policy\Task\TaskAccessPolicy;
use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileAssignmentService;
use App\Application\Utils\Collection\CollectionUtils;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;

final readonly class AssetCreateUseCase
{
    public function __construct(
        private TaskAccessPolicy $taskAccessPolicy,
        private TaskRepositoryInterface $taskRepository,
        private AssetRepositoryInterface $assetRepository,
        private AssetImageLinkInterface $assetImageLink,
        private AssetTaskLinkInterface $assetTaskLink,
        private FileAssignmentService $fileAssignmentService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(
        AssetCreateModel $model,
        string $userId,
        string $accountId,
        ?string $taskId = null,
    ): AssetViewModel {
        $taskFromRoute = $taskId !== null;
        $taskIds = $taskFromRoute ? [$taskId] : $model->taskIds;

        // PREPARE: no locks, checks on immutable facts.
        $tasksById = CollectionUtils::keyById($this->taskRepository->listByIds($taskIds, $accountId));

        foreach ($taskIds as $id) {
            if (!isset($tasksById[$id])) {
                throw $taskFromRoute ? TaskNotFoundException::forResource($id) : TaskNotFoundException::forPayload($id);
            }
        }

        $usersByTaskId = $this->taskRepository->listUsersByTaskIds($taskIds);
        if (!$this->taskAccessPolicy->canAccessAll($taskIds, $usersByTaskId, $userId)) {
            throw $taskFromRoute ? UnauthorizedTaskAccessException::create() : UnauthorizedTaskAccessException::forPayload();
        }

        $now = new DateTimeImmutable();
        $asset = new AssetModel(
            id: UidUtils::generateString(),
            accountId: $accountId,
            name: $model->name,
            price: $model->price,
            type: $model->type,
            ownerId: $userId,
            createdAt: $now,
            updatedAt: $now,
        );

        $fileChanges = $this->fileAssignmentService->prepare([], $model->getFileIds(), $userId);

        // TRANSACTION
        $savedAsset = $this->transactionManager->run(
            function () use ($asset, $taskIds, $fileChanges): AssetModel {
                // MUTATE
                $saved = $this->assetRepository->save($asset);
                $this->fileAssignmentService->apply($this->assetImageLink, $saved->id, $fileChanges->newFileIds);
                $this->assetTaskLink->replace($saved->id, $taskIds);

                return $saved;
            },
        );

        return $this->assetRepository->findView($savedAsset->id, $accountId)
            ?? throw AssetNotFoundException::afterGet($savedAsset->id);
    }
}
