<?php

declare(strict_types=1);

namespace App\Application\UseCase\Notification\Action;

use App\Application\Exception\Notification\NotificationPreferencesNotFoundException;
use App\Application\Exception\ValidationException;
use App\Application\Mapper\Notification\NotificationPreferenceViewModelMapper;
use App\Application\Model\Notification\Action\UpdateNotificationPreferencesModel;
use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Model\Notification\Read\NotificationPreferenceViewModel;
use App\Application\Policy\Notification\UpdateNotificationPreferencesPolicy;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;

final readonly class NotificationUpdateUseCase
{
    public function __construct(
        private NotificationPreferenceRepositoryInterface $preferenceRepository,
        private UpdateNotificationPreferencesPolicy $policy,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    /** @return list<NotificationPreferenceViewModel> */
    public function execute(
        UpdateNotificationPreferencesModel $model,
        string $currentUserId,
        string $accountId,
    ): array {
        $error = $this->policy->validate($model);
        if ($error !== null) {
            throw new ValidationException($error);
        }

        $updates = [];

        foreach ($model->preferences as $item) {
            // A repeated type keeps the last entry.
            $updates[$item->type->value] = new NotificationPreferenceModel(
                type: $item->type,
                enabled: $item->enabled,
                channels: $item->channels,
            );
        }

        $preferences = $this->transactionManager->run(
            fn (): NotificationPreferencesModel => $this->preferenceRepository->merge(
                $currentUserId,
                $accountId,
                NotificationPreferenceModel::defaults(),
                array_values($updates),
            ) ?? throw NotificationPreferencesNotFoundException::afterGet($currentUserId),
        );

        return NotificationPreferenceViewModelMapper::fromModelList($preferences->resolved());
    }
}
