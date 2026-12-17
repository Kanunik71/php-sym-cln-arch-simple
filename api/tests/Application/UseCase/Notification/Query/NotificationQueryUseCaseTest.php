<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Notification\Query;

use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\UseCase\Notification\Query\NotificationQueryUseCase;
use App\Tests\DatabaseTestCase;

final class NotificationQueryUseCaseTest extends DatabaseTestCase
{
    public function testReturnsPreferences(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $getNotificationPreferences = $this->bed->get(NotificationQueryUseCase::class);

        $result = $getNotificationPreferences->execute(currentUserId: $user->getId());

        $this->assertCount(1, $result);
        $this->assertSame(NotificationTypeEnum::UserUpdated, $result[0]->type);
        $this->assertSame([NotificationChannelEnum::Email, NotificationChannelEnum::Sms], $result[0]->channels);
    }

    public function testReturnsCatalogDefaultWhenNothingStored(): void
    {
        $user = $this->bed->createUser(
            email: 'john@example.com',
            withDefaultNotificationPreferences: false,
        );
        $getNotificationPreferences = $this->bed->get(NotificationQueryUseCase::class);

        $result = $getNotificationPreferences->execute(currentUserId: $user->getId());

        $this->assertCount(1, $result);
        $this->assertSame(NotificationTypeEnum::UserUpdated, $result[0]->type);
        $this->assertTrue($result[0]->enabled);
        $this->assertSame([NotificationChannelEnum::Email, NotificationChannelEnum::Sms], $result[0]->channels);
        $this->assertNull($this->bed->findNotificationPreference($user->getId(), NotificationTypeEnum::UserUpdated));
    }
}
