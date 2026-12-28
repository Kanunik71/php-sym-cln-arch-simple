<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\Account;

use App\Application\Exception\ValidationException;
use App\Application\Model\Account\AccountModel;
use App\Application\ValueObject\Account\AccountNameVo;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class AccountModelTest extends TestCase
{
    public function testCreateTrimsNameAndGeneratesId(): void
    {
        $account = AccountModel::create('  Demo  ', 'owner-id');

        self::assertMatchesRegularExpression('/^[0-9a-fA-F-]{36}$/', $account->id);
        self::assertSame('Demo', $account->name);
        self::assertSame('owner-id', $account->ownerId);
        self::assertInstanceOf(DateTimeImmutable::class, $account->createdAt);
        self::assertSame($account->createdAt, $account->updatedAt);
    }

    public function testAcceptsNameAtMaxLength(): void
    {
        $name = str_repeat('a', AccountNameVo::MAX_LENGTH);

        self::assertSame($name, (new AccountModel(
            id: 'id',
            name: $name,
            ownerId: 'owner',
            createdAt: new DateTimeImmutable(),
            updatedAt: new DateTimeImmutable(),
        ))->name);
    }

    public function testRejectsBlankName(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Account name must not be empty.');

        AccountModel::create('   ', 'owner-id');
    }

    public function testRejectsNameExceedingMaxLength(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(sprintf(
            'Account name must not exceed %d characters.',
            AccountNameVo::MAX_LENGTH,
        ));

        new AccountModel(
            id: 'id',
            name: str_repeat('a', AccountNameVo::MAX_LENGTH + 1),
            ownerId: 'owner',
            createdAt: new DateTimeImmutable(),
            updatedAt: new DateTimeImmutable(),
        );
    }

    public function testWithNamePreservesIdentityAndOwner(): void
    {
        $createdAt = new DateTimeImmutable('2024-01-01T00:00:00+00:00');
        $account = new AccountModel(
            id: 'account-id',
            name: 'Old',
            ownerId: 'owner-id',
            createdAt: $createdAt,
            updatedAt: $createdAt,
        );

        $renamed = $account->withName('  New  ');

        self::assertSame('account-id', $renamed->id);
        self::assertSame('New', $renamed->name);
        self::assertSame('owner-id', $renamed->ownerId);
        self::assertSame($createdAt, $renamed->createdAt);
        self::assertNotSame($account->updatedAt, $renamed->updatedAt);
    }
}
