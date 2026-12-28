<?php

declare(strict_types=1);

namespace App\Application\Service\User\Lifecycle;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\User\UserRegisteredEvent;
use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Model\User\UserModel;
use App\Application\Port\Outbox\OutboxWriterInterface;
use LogicException;

final readonly class UserLifecycleService
{
    public function __construct(
        private OutboxWriterInterface $outbox,
    ) {
    }

    public function afterUserPersisted(UserModel $user, bool $created = false, ?string $accountId = null): void
    {
        if ($created) {
            $this->outbox->addMessage(
                OutboxTypeEnum::UserRegistered,
                new UserRegisteredEvent(userId: $user->id, accountId: $accountId),
            );

            return;
        }

        if ($accountId === null) {
            throw new LogicException('Account id is required for the user.updated event.');
        }

        $this->outbox->addMessage(
            OutboxTypeEnum::UserUpdated,
            new UserUpdatedEvent(userId: $user->id, accountId: $accountId),
        );
    }
}
