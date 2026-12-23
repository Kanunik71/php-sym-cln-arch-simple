<?php

declare(strict_types=1);

namespace App\Tests\Application\Policy\User;

use App\Application\Policy\User\PasswordPolicy;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    public function testAcceptsMinimumLength(): void
    {
        self::assertNull((new PasswordPolicy())->validate('123456'));
    }

    public function testAcceptsMaximumLength(): void
    {
        self::assertNull((new PasswordPolicy())->validate(str_repeat('a', PasswordPolicy::MAX_LENGTH)));
    }

    public function testRejectsTooShortPassword(): void
    {
        self::assertSame(
            'Password must be between 6 and 72 bytes.',
            (new PasswordPolicy())->validate('12345'),
        );
    }

    public function testRejectsTooLongPassword(): void
    {
        self::assertSame(
            'Password must be between 6 and 72 bytes.',
            (new PasswordPolicy())->validate(str_repeat('a', PasswordPolicy::MAX_LENGTH + 1)),
        );
    }

    public function testDoesNotTrimPassword(): void
    {
        self::assertNull((new PasswordPolicy())->validate(' 12345 '));
    }
}
