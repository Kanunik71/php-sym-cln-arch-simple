<?php

declare(strict_types=1);

namespace App\Application\Exception\File;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class UnauthorizedFileAccessException extends CodedException
{
    public static function forUser(string $fileId, string $userId): self
    {
        return new self(
            sprintf('User "%s" cannot access file "%s".', $userId, $fileId),
            FailureRoleEnum::AccessDenied,
        );
    }

    public static function forPayload(string $fileId, string $userId): self
    {
        return new self(
            sprintf('User "%s" cannot attach file "%s".', $userId, $fileId),
            FailureRoleEnum::UnprocessablePayload,
        );
    }

    public static function invalidSignature(string $fileId): self
    {
        return new self(
            sprintf('Download signature for file "%s" is invalid.', $fileId),
            FailureRoleEnum::AccessDenied,
        );
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::UnauthorizedFileAccess;
    }
}
