<?php

declare(strict_types=1);

namespace App\Tests\Application\ValueObject\Account;

use App\Application\Exception\ValidationException;
use App\Application\ValueObject\Account\AccountNameVo;
use LogicException;
use PHPUnit\Framework\TestCase;

final class AccountNameVoTest extends TestCase
{
    public function testTrimsAndReturnsName(): void
    {
        $name = new AccountNameVo('  Acme Corp  ');

        self::assertSame('Acme Corp', $name->toString());
        self::assertSame('Acme Corp', (string) $name);
    }

    public function testAcceptsMaxLength(): void
    {
        $value = str_repeat('a', AccountNameVo::MAX_LENGTH);

        self::assertSame($value, (new AccountNameVo($value))->toString());
    }

    public function testRejectsBlankName(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Account name must not be empty.');

        new AccountNameVo('   ');
    }

    public function testRejectsNameExceedingMaxLength(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(sprintf(
            'Account name must not exceed %d characters.',
            AccountNameVo::MAX_LENGTH,
        ));

        new AccountNameVo(str_repeat('a', AccountNameVo::MAX_LENGTH + 1));
    }

    public function testFromStorageRejectsCorruptValue(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Corrupt account name in storage.');

        AccountNameVo::fromStorage('   ');
    }

    public function testFromStorageAcceptsValidValue(): void
    {
        self::assertSame('Stored', AccountNameVo::fromStorage(' Stored ')->toString());
    }
}
