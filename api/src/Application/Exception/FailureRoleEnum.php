<?php

declare(strict_types=1);

namespace App\Application\Exception;

/**
 * Why a use case rejected the request.
 *
 * The role is a property of the refusal, not of the exception class: a request
 * that cannot be parsed is `MalformedPayload`, a parsed request that violates a
 * rule is `UnprocessablePayload`, a resource the request targets is
 * `TargetResourceMissing` (a resource referenced from the payload is not: that
 * is `UnprocessablePayload`), an invariant broken after write is
 * `InternalError`. HTTP statuses are derived from the role outside Application
 * (`Presentation/Http/ApiExceptionSubscriber`).
 */
enum FailureRoleEnum
{
    case MalformedPayload;
    case UnprocessablePayload;
    case TargetResourceMissing;
    case AccessDenied;
    case StateConflict;
    case Unauthenticated;
    case InternalError;
}
