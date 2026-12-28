<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Account\Query;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\UseCase\Account\Query\AccountListQueryUseCase;
use App\Tests\DatabaseTestCase;

final class AccountListQueryUseCaseTest extends DatabaseTestCase
{
    public function testListsOnlyActiveAccountsWithRoles(): void
    {
        $user = $this->bed->createUser(email: 'list@example.com');
        $ownAccountId = $this->bed->createOwnedAccount($user, 'Own');
        $other = $this->bed->createUser(email: 'other@example.com');
        $memberAccountId = $this->bed->createOwnedAccount($other, 'Joined');
        $this->bed->addAccountMember($memberAccountId, $user->getId(), AccountRoleEnum::Admin);

        $deletedAccountId = $this->bed->createAccountFor($user->getId(), 'Deleted');
        $deleted = $this->bed->accountRepository()->findById($deletedAccountId);
        self::assertNotNull($deleted);
        $this->bed->run(fn () => $this->bed->accountRepository()->softDelete($deleted));

        $foreign = $this->bed->createUser(email: 'foreign@example.com');
        $foreignAccountId = $this->bed->createOwnedAccount($foreign, 'Foreign');

        $accounts = $this->bed->get(AccountListQueryUseCase::class)->execute($user->getId());

        self::assertCount(2, $accounts);
        $byId = [];
        foreach ($accounts as $account) {
            $byId[$account->id] = $account;
        }

        self::assertArrayHasKey($ownAccountId, $byId);
        self::assertArrayHasKey($memberAccountId, $byId);
        self::assertArrayNotHasKey($deletedAccountId, $byId);
        self::assertArrayNotHasKey($foreignAccountId, $byId);
        self::assertSame(AccountRoleEnum::Owner, $byId[$ownAccountId]->role);
        self::assertSame(AccountRoleEnum::Admin, $byId[$memberAccountId]->role);
    }
}
