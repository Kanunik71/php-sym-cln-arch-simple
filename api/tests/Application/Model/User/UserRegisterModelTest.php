<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\User;

use App\Application\Exception\ValidationException;
use App\Application\Model\User\Action\UserRegisterModel;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\PhoneVo;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UserRegisterModelTest extends TestCase
{
    public function testParsesEmailIntoValueObject(): void
    {
        $model = UserRegisterModel::fromArray([
            'email' => '  John@Example.com ',
            'password' => 'secret123',
        ]);

        $this->assertInstanceOf(EmailVo::class, $model->email);
        $this->assertSame('john@example.com', $model->email->toString());
        $this->assertSame('john@example.com', $model->toArray()['email']);
    }

    public function testRejectsInvalidEmail(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Email is invalid.');

        UserRegisterModel::fromArray([
            'email' => 'not-an-email',
            'password' => 'secret123',
        ]);
    }

    public function testParsesPhoneIntoValueObject(): void
    {
        $model = UserRegisterModel::fromArray([
            'email' => 'john@example.com',
            'password' => 'secret123',
            'phone' => '+7 (900) 123-45-67',
        ]);

        $this->assertInstanceOf(PhoneVo::class, $model->phone);
        $this->assertSame('+79001234567', $model->phone->toString());
        $this->assertSame('+79001234567', $model->toArray()['phone']);
    }

    public function testRejectsMissingEmail(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "email" is required.');

        UserRegisterModel::fromArray([
            'password' => 'secret123',
        ]);
    }
}
