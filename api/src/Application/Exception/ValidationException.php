<?php

declare(strict_types=1);

namespace App\Application\Exception;

/**
 * A parsed request that violates a rule: field length, format, range, a
 * cross-field requirement or a reference from the body to a missing entity.
 * The value came from the client, so the role maps to `422`.
 */
final class ValidationException extends CodedException
{
    public function __construct(string $message)
    {
        parent::__construct($message, FailureRoleEnum::UnprocessablePayload);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::ValidationError;
    }
}
