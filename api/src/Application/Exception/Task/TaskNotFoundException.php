<?php

declare(strict_types=1);

namespace App\Application\Exception\Task;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class TaskNotFoundException extends CodedException
{
    public static function forResource(string $id): self
    {
        return new self(sprintf('Task with id "%s" not found.', $id), FailureRoleEnum::TargetResourceMissing);
    }

    public static function forPayload(string $id): self
    {
        return new self(sprintf('Referenced task with id "%s" not found.', $id), FailureRoleEnum::UnprocessablePayload);
    }

    public static function afterGet(string $id): self
    {
        return new self(
            sprintf('Task with id "%s" not found when requested.', $id),
            FailureRoleEnum::InternalError,
        );
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::TaskNotFound;
    }
}
