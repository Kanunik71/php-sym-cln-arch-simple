<?php

declare(strict_types=1);

namespace App\Application\Exception\Task;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class InvalidTaskStatusTransitionException extends CodedException
{
    public static function fromTo(TaskStatusEnum $from, TaskStatusEnum $to): self
    {
        return new self(
            sprintf('Cannot transition task status from "%s" to "%s".', $from->value, $to->value),
            FailureRoleEnum::StateConflict,
        );
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::InvalidTaskStatusTransition;
    }
}
