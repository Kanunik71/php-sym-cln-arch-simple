<?php

declare(strict_types=1);

namespace App\Application\Exception\Asset;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class AssetUpdateConflictException extends CodedException
{
    public static function forAsset(string $id): self
    {
        return new self(
            sprintf('Asset "%s" was modified by another request.', $id),
            FailureRoleEnum::StateConflict,
        );
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::AssetUpdateConflict;
    }
}
