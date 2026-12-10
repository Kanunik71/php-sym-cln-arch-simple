<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Security;

use App\Application\Exception\ErrorCodeEnum;
use App\Infrastructure\Security\JwtAuthenticationFailureSubscriber;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationFailureEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTInvalidEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTNotFoundEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class JwtAuthenticationFailureSubscriberTest extends TestCase
{
    public function testRendersNotFoundTokenInTheErrorEnvelope(): void
    {
        $event = new JWTNotFoundEvent(
            new AuthenticationException('JWT Token not found'),
            null,
            Request::create('/api/tasks'),
        );

        (new JwtAuthenticationFailureSubscriber())->render($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame([
            'error' => 'JWT Token not found',
            'codeId' => ErrorCodeEnum::InvalidCredentials->value,
        ], $this->body($response));
    }

    public function testRendersAuthenticationFailureInTheErrorEnvelope(): void
    {
        $event = new AuthenticationFailureEvent(
            new AuthenticationException('Invalid JWT Token'),
            null,
            Request::create('/api/tasks'),
        );

        (new JwtAuthenticationFailureSubscriber())->render($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(ErrorCodeEnum::InvalidCredentials->value, $this->body($response)['codeId']);
    }

    public function testRendersInvalidTokenInTheErrorEnvelope(): void
    {
        $event = new JWTInvalidEvent(
            new AuthenticationException('Invalid JWT Token'),
            null,
            Request::create('/api/tasks'),
        );

        (new JwtAuthenticationFailureSubscriber())->render($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertSame(ErrorCodeEnum::InvalidCredentials->value, $this->body($response)['codeId']);
    }

    /** @return array<mixed> */
    private function body(Response $response): array
    {
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
