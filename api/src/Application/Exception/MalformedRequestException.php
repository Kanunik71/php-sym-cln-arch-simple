<?php

declare(strict_types=1);

namespace App\Application\Exception;

use Throwable;

/**
 * A request that cannot be parsed: malformed JSON, a field of the wrong type, a
 * missing required field, an unknown enum value, a malformed UUID or query
 * string. Raised by `Presentation/Controller/BaseController::parse` at the HTTP
 * boundary; the role maps to `400`.
 */
final class MalformedRequestException extends CodedException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, FailureRoleEnum::MalformedPayload, $previous);
    }

    public function getCodeId(): ErrorCodeEnum
    {
        return ErrorCodeEnum::ValidationError;
    }
}
