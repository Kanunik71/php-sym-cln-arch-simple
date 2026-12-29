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
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Exception\InvalidArgumentException as InvalidUidException;
use Throwable;

final readonly class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private bool $debug,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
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
        if ($this->isAccountContextRequired($throwable)) {
            return Response::HTTP_FORBIDDEN;
        }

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

        if ($throwable instanceof InvalidUidException) {
            return Response::HTTP_UNPROCESSABLE_ENTITY;
        }

        return Response::HTTP_INTERNAL_SERVER_ERROR;
    }

    /** @return array<string, string> */
    private function body(Throwable $throwable, int $status): array
    {
        if ($this->isAccountContextRequired($throwable)) {
            return (new ErrorResponseModel(
                error: 'Account context is required.',
                codeId: ErrorCodeEnum::AccountRequired,
            ))->toArray();
        }

        if ($status >= Response::HTTP_INTERNAL_SERVER_ERROR && !$this->debug) {
            return (new ErrorResponseModel(
                error: 'Internal server error.',
                codeId: ErrorCodeEnum::ValidationError,
            ))->toArray();
        }

        return ErrorResponseModel::fromThrowable($throwable)->toArray();
    }

    private function isAccountContextRequired(Throwable $throwable): bool
    {
        $isAccessDenied = $throwable instanceof AccessDeniedException
            || ($throwable instanceof AccessDeniedHttpException
                && ($throwable->getPrevious() instanceof AccessDeniedException || $throwable->getStatusCode() === 403));

        if (!$isAccessDenied) {
            return false;
        }

        $token = $this->tokenStorage->getToken();

        if ($token === null) {
            return false;
        }

        $roles = $token->getRoleNames();

        return in_array('ROLE_USER', $roles, true) && !in_array('ROLE_ACCOUNT', $roles, true);
    }
}
