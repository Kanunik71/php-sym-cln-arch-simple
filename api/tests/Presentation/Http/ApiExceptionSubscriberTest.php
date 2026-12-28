<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Http;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Exception\Account\AccountMemberAlreadyExistsException;
use App\Application\Exception\Account\AccountMemberNotFoundException;
use App\Application\Exception\Account\AccountNotFoundException;
use App\Application\Exception\Account\AccountOwnerCannotBeRemovedException;
use App\Application\Exception\Account\UnauthorizedAccountAccessException;
use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Asset\UnauthorizedAssetAccessException;
use App\Application\Exception\Auth\InvalidRefreshTokenException;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Exception\File\FileAlreadyAttachedException;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\MalformedRequestException;
use App\Application\Exception\Task\InvalidTaskStatusTransitionException;
use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\Exception\User\InvalidCredentialsException;
use App\Application\Exception\User\UserAlreadyExistsException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Exception\ValidationException;
use App\Presentation\Http\ApiExceptionSubscriber;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Exception\InvalidArgumentException as InvalidUidException;
use Throwable;

final class ApiExceptionSubscriberTest extends TestCase
{
    public function testMalformedRequestBecomesBadRequest(): void
    {
        $event = $this->exceptionEvent('/api/users', new MalformedRequestException('Invalid JSON payload.'));

        $this->subscriber()->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame([
            'error' => 'Invalid JSON payload.',
            'codeId' => ErrorCodeEnum::ValidationError->value,
        ], $this->body($response));
    }

    public function testValidationBecomesUnprocessableEntity(): void
    {
        $event = $this->exceptionEvent('/api/auth/register', new ValidationException('Password must be between 6 and 72 bytes.'));

        $this->subscriber()->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame([
            'error' => 'Password must be between 6 and 72 bytes.',
            'codeId' => ErrorCodeEnum::ValidationError->value,
        ], $this->body($response));
    }

    public function testPlainInvalidArgumentBecomesServerError(): void
    {
        $event = $this->exceptionEvent('/api/users', new InvalidArgumentException('Batch size must be at least 1.'));

        $this->subscriber(debug: false)->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame([
            'error' => 'Internal server error.',
            'codeId' => ErrorCodeEnum::ValidationError->value,
        ], $this->body($response));
    }

    public function testInternalErrorRoleBecomesServerError(): void
    {
        $event = $this->exceptionEvent('/api/tasks/1/assets', AssetNotFoundException::afterGet('id'));

        $this->subscriber(debug: false)->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame([
            'error' => 'Internal server error.',
            'codeId' => ErrorCodeEnum::ValidationError->value,
        ], $this->body($response));
    }

    public function testInvalidUuidInPathBecomesUnprocessableEntity(): void
    {
        $event = $this->exceptionEvent('/api/users/not-a-uuid', new InvalidUidException('Invalid UUID.'));

        $this->subscriber()->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame('Invalid UUID.', $this->body($response)['error']);
    }

    public function testHidesInternalMessageOutsideDebug(): void
    {
        $event = $this->exceptionEvent('/api/users', new RuntimeException('SQLSTATE connection refused'));

        $this->subscriber(debug: false)->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame([
            'error' => 'Internal server error.',
            'codeId' => ErrorCodeEnum::ValidationError->value,
        ], $this->body($response));
    }

    public function testKeepsAResponseBuiltByAnotherListener(): void
    {
        $event = $this->exceptionEvent('/api/users', new RuntimeException('boom'));
        $event->setResponse(new JsonResponse(['error' => 'from security'], Response::HTTP_UNAUTHORIZED));

        $this->subscriber()->onException($event);

        self::assertSame(Response::HTTP_UNAUTHORIZED, $event->getResponse()?->getStatusCode());
        self::assertSame(['error' => 'from security'], $this->body($event->getResponse()));
    }

    public function testIgnoresNonApiRequests(): void
    {
        $event = $this->exceptionEvent('/health', new RuntimeException('boom'));

        $this->subscriber()->onException($event);

        self::assertFalse($event->hasResponse());
    }

    /**
     * @return iterable<string, array{Throwable, int, ErrorCodeEnum}>
     */
    public static function codedExceptions(): iterable
    {
        yield 'resource missing' => [
            TaskNotFoundException::forResource('id'),
            Response::HTTP_NOT_FOUND,
            ErrorCodeEnum::TaskNotFound,
        ];
        yield 'payload task reference' => [
            TaskNotFoundException::forPayload('id'),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            ErrorCodeEnum::TaskNotFound,
        ];
        yield 'payload file reference' => [
            FileNotFoundException::forPayload('id'),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            ErrorCodeEnum::FileNotFound,
        ];
        yield 'payload user reference' => [
            UserNotFoundException::forPayload('id'),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            ErrorCodeEnum::UserNotFound,
        ];
        yield 'asset not found' => [
            AssetNotFoundException::forResource('id'),
            Response::HTTP_NOT_FOUND,
            ErrorCodeEnum::AssetNotFound,
        ];
        yield 'asset access' => [
            UnauthorizedAssetAccessException::create(),
            Response::HTTP_FORBIDDEN,
            ErrorCodeEnum::UnauthorizedAssetAccess,
        ];
        yield 'user already exists' => [
            UserAlreadyExistsException::withEmail('user@example.com'),
            Response::HTTP_CONFLICT,
            ErrorCodeEnum::UserAlreadyExists,
        ];
        yield 'invalid credentials' => [
            InvalidCredentialsException::create(),
            Response::HTTP_UNAUTHORIZED,
            ErrorCodeEnum::InvalidCredentials,
        ];
        yield 'invalid refresh token' => [
            InvalidRefreshTokenException::create(),
            Response::HTTP_UNAUTHORIZED,
            ErrorCodeEnum::InvalidRefreshToken,
        ];
        yield 'invalid status transition' => [
            InvalidTaskStatusTransitionException::fromTo(TaskStatusEnum::Initial, TaskStatusEnum::Finished),
            Response::HTTP_CONFLICT,
            ErrorCodeEnum::InvalidTaskStatusTransition,
        ];
        yield 'account not found' => [
            AccountNotFoundException::forResource('id'),
            Response::HTTP_NOT_FOUND,
            ErrorCodeEnum::AccountNotFound,
        ];
        yield 'unauthorized account access' => [
            UnauthorizedAccountAccessException::create(),
            Response::HTTP_FORBIDDEN,
            ErrorCodeEnum::UnauthorizedAccountAccess,
        ];
        yield 'account owner cannot be removed' => [
            AccountOwnerCannotBeRemovedException::create(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            ErrorCodeEnum::AccountOwnerCannotBeRemoved,
        ];
        yield 'account member already exists' => [
            AccountMemberAlreadyExistsException::create(),
            Response::HTTP_CONFLICT,
            ErrorCodeEnum::AccountMemberAlreadyExists,
        ];
        yield 'account member not found' => [
            AccountMemberNotFoundException::forResource('id'),
            Response::HTTP_NOT_FOUND,
            ErrorCodeEnum::AccountMemberNotFound,
        ];
        yield 'file already attached' => [
            FileAlreadyAttachedException::create(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            ErrorCodeEnum::FileAlreadyAttached,
        ];
    }

    #[DataProvider('codedExceptions')]
    public function testCodedExceptionUsesTheStatusOfItsRole(
        Throwable $throwable,
        int $status,
        ErrorCodeEnum $codeId,
    ): void {
        $event = $this->exceptionEvent('/api/resource', $throwable);

        $this->subscriber()->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($codeId->value, $this->body($response)['codeId']);
    }

    public function testAccessDeniedWithoutAccountRoleBecomesAccountRequired(): void
    {
        $event = $this->exceptionEvent(
            '/api/users',
            new AccessDeniedHttpException('Access Denied.', new AccessDeniedException('Access Denied.')),
        );

        $this->subscriber(roles: ['ROLE_USER'])->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame([
            'error' => 'Account context is required.',
            'codeId' => ErrorCodeEnum::AccountRequired->value,
        ], $this->body($response));
    }

    public function testAccessDeniedExceptionWithoutAccountRoleBecomesAccountRequired(): void
    {
        $event = $this->exceptionEvent('/api/tasks', new AccessDeniedException('Access Denied.'));

        $this->subscriber(roles: ['ROLE_USER'])->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(ErrorCodeEnum::AccountRequired->value, $this->body($response)['codeId']);
    }

    public function testAccessDeniedWithAccountRoleKeepsForbidden(): void
    {
        $event = $this->exceptionEvent(
            '/api/users',
            new AccessDeniedHttpException('Access Denied.', new AccessDeniedException('Access Denied.')),
        );

        $this->subscriber(roles: ['ROLE_USER', 'ROLE_ACCOUNT'])->onException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(ErrorCodeEnum::ValidationError->value, $this->body($response)['codeId']);
    }

    /** @param list<string>|null $roles */
    private function subscriber(bool $debug = false, ?array $roles = null): ApiExceptionSubscriber
    {
        $tokenStorage = $this->createMock(TokenStorageInterface::class);

        if ($roles !== null) {
            $token = $this->createMock(TokenInterface::class);
            $token->method('getRoleNames')->willReturn($roles);
            $tokenStorage->method('getToken')->willReturn($token);
        }

        return new ApiExceptionSubscriber($debug, $tokenStorage);
    }

    private function exceptionEvent(string $path, Throwable $throwable): ExceptionEvent
    {
        return new ExceptionEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create($path),
            HttpKernelInterface::MAIN_REQUEST,
            $throwable,
        );
    }

    /** @return array<mixed> */
    private function body(Response $response): array
    {
        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
