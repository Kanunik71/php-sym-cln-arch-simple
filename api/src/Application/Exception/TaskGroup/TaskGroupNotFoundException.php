<?php

declare(strict_types=1);

namespace App\Application\Exception\TaskGroup;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class TaskGroupNotFoundException extends CodedException
{
    public static function forResource(string $id): self
    {
        return new self(sprintf('TaskGroup with id "%s" not found.', $id), FailureRoleEnum::TargetResourceMissing);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::TaskGroupNotFound;
    }
}
