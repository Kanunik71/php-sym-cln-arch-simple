<?php

declare(strict_types=1);

namespace App\Application\UseCase\Account\Query;

use App\Application\Model\Account\Read\AccountViewModel;
use App\Application\Port\Account\AccountRepositoryInterface;

final readonly class AccountListQueryUseCase
{
    public function __construct(
        private AccountRepositoryInterface $accountRepository,
    ) {
    }

    /** @return list<AccountViewModel> */
    public function execute(string $currentUserId): array
    {
        return $this->accountRepository->listViewsByUserId($currentUserId);
    }
}
