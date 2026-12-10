<?php

declare(strict_types=1);

namespace App\Application\Exception\Asset;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class UnauthorizedAssetAccessException extends CodedException
{
    public static function create(): self
    {
        return new self('You are not allowed to access this asset.', FailureRoleEnum::AccessDenied);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::UnauthorizedAssetAccess;
    }
}
