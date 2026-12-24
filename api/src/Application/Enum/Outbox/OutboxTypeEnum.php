<?php

declare(strict_types=1);

namespace App\Application\Enum\Outbox;

/**
 * Stable outbox contract types. The value is stored in `outbox_messages.type`
 * and is part of the row contract; it does not depend on PHP class names.
 */
enum OutboxTypeEnum: string
{
    case TaskCreated = 'task.created';
    case FileDetached = 'file.detached';
    case TaskGroupRecalculationByTaskRequested = 'task_group.recalculation_by_task_requested';
    case TaskGroupRecalculationByGroupIdsRequested = 'task_group.recalculation_by_group_ids_requested';
    case UserRegistered = 'user.registered';
    case UserUpdated = 'user.updated';
    case StoragePurge = 'storage.purge';

    /**
     * @return list<OutboxTypeEnum>
     */
    public static function eventTypes(): array
    {
        $types = [];

        foreach (self::cases() as $type) {
            if ($type === self::StoragePurge) {
                continue;
            }

            $types[] = $type;
        }

        return $types;
    }
}
