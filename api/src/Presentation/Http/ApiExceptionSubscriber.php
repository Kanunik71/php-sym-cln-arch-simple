<?php

declare(strict_types=1);

namespace App\Presentation\Http;

use App\Application\Exception\CodedExceptionInterface;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Model\Http\ErrorResponseModel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Exception\InvalidArgumentException as InvalidUidException;
use Throwable;

/**
 * Renders an uncaught exception of an API request in the application error envelope.
 *
 * The status comes from the failure role of a coded exception: `400` for a request
 * that cannot be parsed, `422` for a parsed request that violates a rule, `404`/`403`/
 * `409`/`401` for domain refusals. Anything else is a server error (masked outside
 * debug). Authentication failures (JWT) are rendered by the security layer itself.
 */
final readonly class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private bool $debug,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the security listener (priority 1), before the error page (-128).
            KernelEvents::EXCEPTION => ['onException', -1],
        ];
    }

    public function onException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()
            || $event->hasResponse()
            || !str_starts_with($event->getRequest()->getPathInfo(), '/api')
        ) {
            return;
        }

        $status = $this->status($event->getThrowable());

        $event->setResponse(new JsonResponse(
            $this->body($event->getThrowable(), $status),
            $status,
        ));
        $event->stopPropagation();
    }

    private function status(Throwable $throwable): int
    {
        if ($throwable instanceof HttpExceptionInterface) {
            return $throwable->getStatusCode();
        }

        if ($throwable instanceof AccessDeniedException) {
            return Response::HTTP_FORBIDDEN;
        }

        if ($throwable instanceof CodedExceptionInterface) {
            return match ($throwable->getRole()) {
                FailureRoleEnum::MalformedPayload => Response::HTTP_BAD_REQUEST,
                FailureRoleEnum::UnprocessablePayload => Response::HTTP_UNPROCESSABLE_ENTITY,
                FailureRoleEnum::TargetResourceMissing => Response::HTTP_NOT_FOUND,
                FailureRoleEnum::AccessDenied => Response::HTTP_FORBIDDEN,
                FailureRoleEnum::StateConflict => Response::HTTP_CONFLICT,
                FailureRoleEnum::Unauthenticated => Response::HTTP_UNAUTHORIZED,
                FailureRoleEnum::InternalError => Response::HTTP_INTERNAL_SERVER_ERROR,
            };
        }

        // The path identifier matches the route format but does not parse as a UUID.
        // Symfony Uid throws while the value is used inside the use case; the contract
        // treats it as a validation error (`422`), not as a malformed request (`400`).
        if ($throwable instanceof InvalidUidException) {
            return Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        return Response::HTTP_INTERNAL_SERVER_ERROR;
    }

    /** @return array<string, string> */
    private function body(Throwable $throwable, int $status): array
    {
        if ($status >= Response::HTTP_INTERNAL_SERVER_ERROR && !$this->debug) {
            return (new ErrorResponseModel(
                error: 'Internal server error.',
                codeId: ErrorCodeEnum::ValidationError,
            ))->toArray();
        }

        return ErrorResponseModel::fromThrowable($throwable)->toArray();
    }
}
