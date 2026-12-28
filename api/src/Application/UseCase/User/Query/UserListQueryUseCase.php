<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Query;

use App\Application\Model\Common\PaginationModel;
use App\Application\Model\User\Action\UserSearchModel;
use App\Application\Model\User\Read\UserPageModel;

final readonly class UserListQueryUseCase
{
    public function __construct(
        private UserSearchQueryUseCase $searchUsers,
    ) {
    }

    public function execute(PaginationModel $pagination, string $accountId): UserPageModel
    {
        return $this->searchUsers->execute(
            new UserSearchModel(
                pagination: $pagination,
                criteria: [],
            ),
            $accountId,
        );
    }
}
