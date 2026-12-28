<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Query;

use App\Application\Enum\Common\FilterOperatorEnum;
use App\Application\Enum\Common\SortDirectionEnum;
use App\Application\Enum\User\UserFilterFieldEnum;
use App\Application\Enum\User\UserSortFieldEnum;
use App\Application\Model\Common\Filter\DateTimeFilterModel;
use App\Application\Model\Common\Filter\StringFilterModel;
use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Common\SortModel;
use App\Application\Model\User\Action\UserSearchModel;
use App\Application\Model\User\Read\UserPageModel;
use App\Application\Model\User\Read\UserViewModel;
use App\Application\Model\User\UserFilterCriterionModel;
use App\Application\Model\User\UserModel;
use App\Application\UseCase\User\Query\UserSearchQueryUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsUserModelTrait;
use DateTimeImmutable;
use InvalidArgumentException;

final class UserSearchQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsUserModelTrait;

    private ?string $accountId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accountId = null;
    }

    public function testReturnsMappedPage(): void
    {
        $firstUser = $this->createUser(
            email: 'other@example.com',
            fname: 'Other',
            lname: 'User',
            city: 'Moscow',
        );
        $this->createUser(
            email: 'demo@example.com',
            fname: 'Demo',
            lname: 'User',
        );

        $page = $this->searchUsers(
            sort: new SortModel(UserSortFieldEnum::Email->value, SortDirectionEnum::Asc),
        );

        $this->assertSame(2, $page->total);
        $this->assertSame(1, $page->page);
        $this->assertSame(20, $page->perPage);
        $this->assertCount(2, $page->items);
        $this->assertUserModelMatches($firstUser, $page->items[1]);
    }

    public function testAppliesDefaultSortWhenModelSortIsNull(): void
    {
        $this->createUser(
            email: 'older@example.com',
            createdAt: new DateTimeImmutable('2023-01-01T00:00:00+00:00'),
        );
        $this->createUser(
            email: 'newer@example.com',
            createdAt: new DateTimeImmutable('2025-01-01T00:00:00+00:00'),
        );

        $page = $this->searchUsers(sort: null);

        $this->assertSame('newer@example.com', $page->items[0]->email);
        $this->assertSame('older@example.com', $page->items[1]->email);
    }

    public function testRejectsInvalidSortField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Field "sort" must be one of');

        $this->searchUsers(
            sort: new SortModel('password', SortDirectionEnum::Asc),
        );
    }

    public function testFilterByEmail(): void
    {
        $this->createUser(email: 'target@example.com', fname: 'Target');
        $this->createUser(email: 'other@example.com', fname: 'Other');

        $page = $this->searchUsers(
            criteria: [
                new UserFilterCriterionModel(
                    UserFilterFieldEnum::Email,
                    new StringFilterModel(FilterOperatorEnum::Eq, value: 'target@example.com'),
                ),
            ],
        );

        $this->assertSame(1, $page->total);
        $this->assertCount(1, $page->items);
        $this->assertSame('target@example.com', $page->items[0]->email);
    }

    public function testFilterByFname(): void
    {
        $this->createUser(email: 'ivan@example.com', fname: 'Ivan');
        $this->createUser(email: 'anna@example.com', fname: 'Anna');

        $page = $this->searchUsers(
            criteria: [
                new UserFilterCriterionModel(
                    UserFilterFieldEnum::Fname,
                    new StringFilterModel(FilterOperatorEnum::Eq, value: 'Ivan'),
                ),
            ],
        );

        $this->assertSame(1, $page->total);
        $this->assertSame('ivan@example.com', $page->items[0]->email);
    }

    public function testFilterByLname(): void
    {
        $this->createUser(email: 'petrov@example.com', lname: 'Petrov');
        $this->createUser(email: 'schmidt@example.com', lname: 'Schmidt');

        $page = $this->searchUsers(
            criteria: [
                new UserFilterCriterionModel(
                    UserFilterFieldEnum::Lname,
                    new StringFilterModel(FilterOperatorEnum::Eq, value: 'Petrov'),
                ),
            ],
        );

        $this->assertSame(1, $page->total);
        $this->assertSame('petrov@example.com', $page->items[0]->email);
    }

    public function testFilterByCity(): void
    {
        $this->createUser(email: 'moscow@example.com', city: 'Moscow');
        $this->createUser(email: 'berlin@example.com', city: 'Berlin');

        $page = $this->searchUsers(
            criteria: [
                new UserFilterCriterionModel(
                    UserFilterFieldEnum::City,
                    new StringFilterModel(FilterOperatorEnum::Eq, value: 'Moscow'),
                ),
            ],
        );

        $this->assertSame(1, $page->total);
        $this->assertSame('moscow@example.com', $page->items[0]->email);
    }

    public function testFilterByCreatedAt(): void
    {
        $createdAt = new DateTimeImmutable('2024-01-15T12:00:00+00:00');
        $this->createUser(email: 'dated@example.com', createdAt: $createdAt);
        $this->createUser(
            email: 'other-date@example.com',
            createdAt: new DateTimeImmutable('2024-06-01T12:00:00+00:00'),
        );

        $page = $this->searchUsers(
            criteria: [
                new UserFilterCriterionModel(
                    UserFilterFieldEnum::CreatedAt,
                    new DateTimeFilterModel(FilterOperatorEnum::Eq, value: $createdAt),
                ),
            ],
        );

        $this->assertSame(1, $page->total);
        $this->assertSame('dated@example.com', $page->items[0]->email);
    }

    public function testSortByEmail(): void
    {
        $this->createUser(email: 'aaa-sort@example.com');
        $this->createUser(email: 'zzz-sort@example.com');

        $this->assertSortOrder(
            field: UserSortFieldEnum::Email,
            ascFirstEmail: 'aaa-sort@example.com',
            ascSecondEmail: 'zzz-sort@example.com',
        );
    }

    public function testSortByFname(): void
    {
        $this->createUser(email: 'fname-a@example.com', fname: 'Alice');
        $this->createUser(email: 'fname-z@example.com', fname: 'Zoya');

        $this->assertSortOrder(
            field: UserSortFieldEnum::Fname,
            ascFirstEmail: 'fname-a@example.com',
            ascSecondEmail: 'fname-z@example.com',
        );
    }

    public function testSortByLname(): void
    {
        $this->createUser(email: 'lname-a@example.com', lname: 'Adams');
        $this->createUser(email: 'lname-z@example.com', lname: 'Zimmerman');

        $this->assertSortOrder(
            field: UserSortFieldEnum::Lname,
            ascFirstEmail: 'lname-a@example.com',
            ascSecondEmail: 'lname-z@example.com',
        );
    }

    public function testSortByCity(): void
    {
        $this->createUser(email: 'city-a@example.com', city: 'Amsterdam');
        $this->createUser(email: 'city-z@example.com', city: 'Zurich');

        $this->assertSortOrder(
            field: UserSortFieldEnum::City,
            ascFirstEmail: 'city-a@example.com',
            ascSecondEmail: 'city-z@example.com',
        );
    }

    public function testSortByCreatedAt(): void
    {
        $this->createUser(
            email: 'older@example.com',
            createdAt: new DateTimeImmutable('2023-01-01T00:00:00+00:00'),
        );
        $this->createUser(
            email: 'newer@example.com',
            createdAt: new DateTimeImmutable('2025-01-01T00:00:00+00:00'),
        );

        $this->assertSortOrder(
            field: UserSortFieldEnum::CreatedAt,
            ascFirstEmail: 'older@example.com',
            ascSecondEmail: 'newer@example.com',
        );
    }

    public function testPagination(): void
    {
        $this->createUser(email: 'page-a@example.com');
        $this->createUser(email: 'page-b@example.com');
        $this->createUser(email: 'page-c@example.com');
        $this->createUser(email: 'page-d@example.com');

        $page = $this->searchUsers(
            pagination: new PaginationModel(page: 1, perPage: 2),
            sort: new SortModel(UserSortFieldEnum::Email->value, SortDirectionEnum::Asc),
        );

        $this->assertSame(1, $page->page);
        $this->assertSame(2, $page->perPage);
        $this->assertSame(4, $page->total);
        $this->assertCount(2, $page->items);
    }

    private function createUser(
        ?string $email = null,
        ?string $password = null,
        ?string $fname = null,
        ?string $lname = null,
        ?string $city = null,
        ?string $id = null,
        ?string $passwordHash = null,
        ?DateTimeImmutable $createdAt = null,
        ?string $phone = null,
    ): UserModel {
        $user = $this->bed->createUser(
            email: $email,
            password: $password,
            fname: $fname,
            lname: $lname,
            city: $city,
            id: $id,
            passwordHash: $passwordHash,
            createdAt: $createdAt,
            phone: $phone,
        );

        if ($this->accountId === null) {
            $this->accountId = $this->bed->createOwnedAccount($user);
        } else {
            $this->bed->addAccountMember($this->accountId, $user->getId());
        }

        return $user;
    }

    /**
     * @param list<UserFilterCriterionModel> $criteria
     */
    private function searchUsers(
        ?PaginationModel $pagination = null,
        ?SortModel $sort = null,
        array $criteria = [],
    ): UserPageModel {
        $searchUsers = $this->bed->get(UserSearchQueryUseCase::class);

        return $searchUsers->execute(
            new UserSearchModel(
                pagination: $pagination ?? new PaginationModel(page: 1, perPage: 20),
                criteria: $criteria,
                sort: $sort,
            ),
            $this->accountId ?? UidUtils::nil(),
        );
    }

    private function assertSortOrder(
        UserSortFieldEnum $field,
        string $ascFirstEmail,
        string $ascSecondEmail,
    ): void {
        $ascPage = $this->searchUsers(
            sort: new SortModel($field->value, SortDirectionEnum::Asc),
        );
        $this->assertEmailOrder($ascPage, $ascFirstEmail, $ascSecondEmail);

        $descPage = $this->searchUsers(
            sort: new SortModel($field->value, SortDirectionEnum::Desc),
        );
        $this->assertEmailOrder($descPage, $ascSecondEmail, $ascFirstEmail);
    }

    private function assertEmailOrder(UserPageModel $page, string $firstEmail, string $secondEmail): void
    {
        $emails = array_map(
            static fn (UserViewModel $user): string => $user->email,
            $page->items,
        );

        $firstIndex = array_search($firstEmail, $emails, true);
        $secondIndex = array_search($secondEmail, $emails, true);

        $this->assertNotFalse($firstIndex, sprintf('Expected email "%s" in results', $firstEmail));
        $this->assertNotFalse($secondIndex, sprintf('Expected email "%s" in results', $secondEmail));
        $this->assertLessThan(
            $secondIndex,
            $firstIndex,
            sprintf('Expected "%s" before "%s"', $firstEmail, $secondEmail),
        );
    }
}
