<?php

declare(strict_types=1);

namespace App\Application\Exception;

/**
 * Why a use case rejected the request.
 *
 * The role is a property of the refusal, not of the exception class: a request
 * that cannot be parsed is `MalformedPayload`, a parsed request that violates a
 * rule is `UnprocessablePayload`, a resource addressed by the request is
 * `ResourceMissing`. HTTP statuses are derived from the role outside Application
 * (`Presentation/Http/ApiExceptionSubscriber`).
 */
enum FailureRoleEnum
{
    case MalformedPayload;
    case UnprocessablePayload;
    case ResourceMissing;
    case AccessDenied;
    case StateConflict;
    case Unauthenticated;
}
