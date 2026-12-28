<?php

declare(strict_types=1);

namespace App\Application\UseCase\Notification\Query;

use App\Application\Exception\Notification\NotificationPreferencesNotFoundException;
use App\Application\Mapper\Notification\NotificationPreferenceViewModelMapper;
use App\Application\Model\Notification\Read\NotificationPreferenceViewModel;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;

final readonly class NotificationQueryUseCase
{
    public function __construct(
        private NotificationPreferenceRepositoryInterface $preferenceRepository,
    ) {
    }

    /** @return list<NotificationPreferenceViewModel> */
    public function execute(string $currentUserId, string $accountId): array
    {
        $preferences = $this->preferenceRepository->findByOwnerId($currentUserId, $accountId)
            ?? throw NotificationPreferencesNotFoundException::afterGet($currentUserId);

        return NotificationPreferenceViewModelMapper::fromModelList($preferences->resolved());
    }
}
