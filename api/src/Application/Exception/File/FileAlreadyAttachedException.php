<?php

declare(strict_types=1);

namespace App\Application\Exception\File;

use App\Application\Exception\CodedException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;

final class FileAlreadyAttachedException extends CodedException
{
    public static function create(): self
    {
        return new self('File is already attached to an asset.', FailureRoleEnum::UnprocessablePayload);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::FileAlreadyAttached;
    }
}
