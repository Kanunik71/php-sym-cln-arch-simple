<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Http\ErrorResponseModel;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Renders JWT failures (missing, expired, invalid token) in the application error
 * envelope, so 401 is the same `{error, codeId}` shape as every other API error.
 */
final readonly class JwtAuthenticationFailureSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            Events::JWT_NOT_FOUND => 'render',
            Events::JWT_EXPIRED => 'render',
            Events::JWT_INVALID => 'render',
            Events::AUTHENTICATION_FAILURE => 'render',
        ];
    }

    public function render(AuthenticationFailureEvent $event): void
    {
        $event->setResponse(new JsonResponse(
            (new ErrorResponseModel(
                error: $event->getException()->getMessage(),
                codeId: ErrorCodeEnum::InvalidCredentials,
            ))->toArray(),
            Response::HTTP_UNAUTHORIZED,
        ));
    }
}
