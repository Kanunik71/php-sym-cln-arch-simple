<?php

declare(strict_types=1);

namespace App\Application\Policy\Task;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Model\Task\Action\TaskChangeStatusModel;

final readonly class ChangeTaskStatusPolicy
{
    /** @return TaskStatusEnum::Active|TaskStatusEnum::Canceled|TaskStatusEnum::Finished|null */
    public function resolveTargetStatus(TaskChangeStatusModel $model): ?TaskStatusEnum
    {
        if ($model->status === TaskStatusEnum::Initial) {
            return null;
        }

        return $model->status;
    }

    /** Required for the Active status. */
    public function resolveEstimateTime(TaskChangeStatusModel $model): ?int
    {
        return $model->estimateTime;
    }

    /** Required for the Canceled status. */
    public function resolveCancelReason(TaskChangeStatusModel $model): ?string
    {
        return $model->cancelReason;
    }
}
