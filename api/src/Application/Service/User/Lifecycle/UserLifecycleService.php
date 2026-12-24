<?php

declare(strict_types=1);

namespace App\Application\Service\User\Lifecycle;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\User\UserRegisteredEvent;
use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Model\User\UserModel;
use App\Application\Port\Outbox\OutboxWriterInterface;

final readonly class UserLifecycleService
{
    public function __construct(
        private OutboxWriterInterface $outbox,
    ) {
    }

    /**
     * Records the user event in the outbox; called inside the write transaction.
     */
    public function afterUserPersisted(UserModel $user, bool $created = false): void
    {
        if ($created) {
            $this->outbox->addMessage(OutboxTypeEnum::UserRegistered, new UserRegisteredEvent(userId: $user->id));

            return;
        }

        $this->outbox->addMessage(OutboxTypeEnum::UserUpdated, new UserUpdatedEvent(userId: $user->id));
    }
}
