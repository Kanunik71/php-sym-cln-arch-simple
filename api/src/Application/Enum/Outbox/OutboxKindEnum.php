<?php

declare(strict_types=1);

namespace App\Application\Enum\Outbox;

enum OutboxKindEnum: string
{
    case DispatchMessage = 'dispatch_message';
    case StoragePurge = 'storage_purge';
}
