<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Action;

use App\Application\Exception\User\InvalidCredentialsException;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\UseCase\User\Action\UserLoginUseCase;
use App\Application\ValueObject\Common\EmailVo;
use App\Tests\DatabaseTestCase;

final class UserLoginUseCaseTest extends DatabaseTestCase
{
    public function testCreatesTokenPairForValidCredentials(): void
    {
        $this->bed->createUser(email: 'john@example.com', password: 'secret123');

        $result = $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(email: new EmailVo('john@example.com'), password: 'secret123'),
        );

        $this->assertNotEmpty($result->token);
        $this->assertNotEmpty($result->refreshToken);
        $this->assertSame('Bearer', $result->tokenType);
        $this->assertSame(900, $result->expiresIn);
    }

    public function testThrowsWhenPasswordIsWrong(): void
    {
        $this->bed->createUser(email: 'john@example.com', password: 'secret123');

        $this->expectException(InvalidCredentialsException::class);

        $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(email: new EmailVo('john@example.com'), password: 'wrong-password'),
        );
    }

    public function testThrowsWhenEmailIsUnknown(): void
    {
        $this->expectException(InvalidCredentialsException::class);

        $this->bed->get(UserLoginUseCase::class)->execute(
            new UserLoginModel(email: new EmailVo('nobody@example.com'), password: 'secret123'),
        );
    }
}
