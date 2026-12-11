<?php

declare(strict_types=1);

namespace App\Application\Exception\Asset;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class AssetNotFoundException extends CodedException
{
    public static function forResource(string $id): self
    {
        return new self(sprintf('Asset with id "%s" not found.', $id), FailureRoleEnum::TargetResourceMissing);
    }

    public static function afterGet(string $id): self
    {
        return new self(
            sprintf('Asset with id "%s" not found when requested.', $id),
            FailureRoleEnum::InternalError,
        );
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::AssetNotFound;
    }
}
