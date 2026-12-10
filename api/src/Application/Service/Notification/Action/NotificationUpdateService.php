<?php

declare(strict_types=1);

namespace App\Application\Service\Notification\Action;

use App\Application\Mapper\Notification\NotificationPreferenceViewModelMapper;
use App\Application\Model\Notification\Action\UpdateNotificationPreferencesModel;
use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\Read\NotificationPreferenceViewModel;
use App\Application\Policy\Notification\UpdateNotificationPreferencesPolicy;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\TransactionManagerInterface;

final readonly class NotificationUpdateService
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
        $this->policy->assertConfigurableTypes($model);

        $existingByType = [];

        foreach ($this->preferenceRepository->listByOwnerId($currentUserId) as $preference) {
            $existingByType[$preference->type->value] = $preference;
        }

        $this->transactionManager->run(
            function () use ($model, $currentUserId, &$existingByType): void {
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
            },
        );

        return NotificationPreferenceViewModelMapper::fromModelList(
            NotificationPreferenceModel::resolve(
                $currentUserId,
                $this->preferenceRepository->listByOwnerId($currentUserId),
            ),
        );
    }
}
