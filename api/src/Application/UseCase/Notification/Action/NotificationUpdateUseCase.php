<?php

declare(strict_types=1);

namespace App\Application\UseCase\Notification\Action;

use App\Application\Exception\ValidationException;
use App\Application\Mapper\Notification\NotificationPreferenceViewModelMapper;
use App\Application\Model\Notification\Action\UpdateNotificationPreferencesModel;
use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\Read\NotificationPreferenceViewModel;
use App\Application\Policy\Notification\UpdateNotificationPreferencesPolicy;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;

final readonly class NotificationUpdateUseCase
{
    public function __construct(
        private NotificationPreferenceRepositoryInterface $preferenceRepository,
        private UpdateNotificationPreferencesPolicy $policy,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    /** @return list<NotificationPreferenceViewModel> */
    public function execute(UpdateNotificationPreferencesModel $model, string $currentUserId): array
    {
        $error = $this->policy->validate($model);
        if ($error !== null) {
            throw new ValidationException($error);
        }

        $existingByType = [];

        foreach ($this->preferenceRepository->listByOwnerId($currentUserId) as $preference) {
            $existingByType[$preference->type->value] = $preference;
        }

        $preferences = $this->transactionManager->run(
            function () use ($model, $currentUserId, $existingByType): array {
                foreach ($model->preferences as $item) {
                    $existing = $existingByType[$item->type->value]
                        ?? NotificationPreferenceModel::defaultFor($currentUserId, $item->type);

                    $updated = $existing->update(
                        enabled: $item->enabled,
                        channels: $item->channels,
                    );

                    // A repeated type must reuse the same row, not insert a second one.
                    $existingByType[$item->type->value] = $updated;

                    $this->preferenceRepository->save($updated);
                }

                return array_values($existingByType);
            },
        );

        return NotificationPreferenceViewModelMapper::fromModelList(
            NotificationPreferenceModel::resolve(
                $currentUserId,
                $preferences,
            ),
        );
    }
}
