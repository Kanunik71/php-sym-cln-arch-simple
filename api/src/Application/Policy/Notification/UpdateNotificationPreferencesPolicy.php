<?php

declare(strict_types=1);

namespace App\Application\Policy\Notification;

use App\Application\Model\Notification\Action\UpdateNotificationPreferencesModel;
use App\Application\Model\Notification\Read\NotificationPreferenceViewModel;

final readonly class UpdateNotificationPreferencesPolicy
{
    public function validate(UpdateNotificationPreferencesModel $model): ?string
    {
        foreach ($model->preferences as $item) {
            $error = $this->validateItem($item);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private function validateItem(NotificationPreferenceViewModel $item): ?string
    {
        if ($item->type->isTransactional()) {
            return sprintf('Notification type "%s" is transactional and cannot be configured.', $item->type->value);
        }

        return null;
    }
}
