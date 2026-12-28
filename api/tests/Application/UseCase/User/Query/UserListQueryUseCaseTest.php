<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Query;

use App\Application\Model\Common\PaginationModel;
use App\Application\UseCase\User\Query\UserListQueryUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsUserModelTrait;
use DateTimeImmutable;

final class UserListQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsUserModelTrait;

    public function testReturnsMappedUsers(): void
    {
        $firstUser = $this->bed->createUser(
            email: 'other@example.com',
            fname: 'Other',
            lname: 'User',
            city: 'Moscow',
        );
        $accountId = $this->bed->createOwnedAccount($firstUser);
        $secondUser = $this->bed->createUser(
            email: 'demo@example.com',
            fname: 'Demo',
            lname: 'User',
        );
        $this->bed->addAccountMember($accountId, $secondUser->getId());

        $page = $this->bed->get(UserListQueryUseCase::class)->execute(
            new PaginationModel(page: 1, perPage: 20),
            $accountId,
        );

        $users = $page->items;

        $this->assertSame(2, $page->total);
        $this->assertCount(2, $users);

        $byId = [];
        foreach ($users as $dto) {
            $byId[$dto->id] = $dto;
        }

        $this->assertArrayHasKey($firstUser->getId(), $byId);
        $this->assertArrayHasKey($secondUser->getId(), $byId);
        $this->assertUserModelMatches($firstUser, $byId[$firstUser->getId()]);
        $this->assertUserModelMatches($secondUser, $byId[$secondUser->getId()]);
    }

    public function testExcludesUsersOutsideCurrentAccount(): void
    {
        $member = $this->bed->createUser(email: 'member@example.com');
        $accountId = $this->bed->createOwnedAccount($member);
        $this->bed->createUser(email: 'outsider@example.com');

        $page = $this->bed->get(UserListQueryUseCase::class)->execute(
            new PaginationModel(page: 1, perPage: 20),
            $accountId,
        );

        $this->assertSame(1, $page->total);
        $this->assertSame('member@example.com', $page->items[0]->email);
    }

    public function testPaginatesByCreatedAtDesc(): void
    {
        $owner = $this->bed->createUser(
            email: 'older@example.com',
            createdAt: new DateTimeImmutable('2023-01-01T00:00:00+00:00'),
        );
        $accountId = $this->bed->createOwnedAccount($owner);
        $newer = $this->bed->createUser(
            email: 'newer@example.com',
            createdAt: new DateTimeImmutable('2025-01-01T00:00:00+00:00'),
        );
        $this->bed->addAccountMember($accountId, $newer->getId());

        $page = $this->bed->get(UserListQueryUseCase::class)->execute(
            new PaginationModel(page: 1, perPage: 1),
            $accountId,
        );

        $this->assertSame(2, $page->total);
        $this->assertSame(1, $page->page);
        $this->assertSame(1, $page->perPage);
        $this->assertCount(1, $page->items);
        $this->assertSame('newer@example.com', $page->items[0]->email);
    }
}
