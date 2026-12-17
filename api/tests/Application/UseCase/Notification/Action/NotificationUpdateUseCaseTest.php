<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Notification\Action;

use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Exception\ValidationException;
use App\Application\Model\Notification\Action\UpdateNotificationPreferencesModel;
use App\Application\Model\Notification\Read\NotificationPreferenceViewModel;
use App\Application\UseCase\Notification\Action\NotificationUpdateUseCase;
use App\Tests\DatabaseTestCase;

final class NotificationUpdateUseCaseTest extends DatabaseTestCase
{
    public function testUpdatesPreferences(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $updateNotificationPreferences = $this->bed->get(NotificationUpdateUseCase::class);

        $result = $updateNotificationPreferences->execute(
            model: new UpdateNotificationPreferencesModel([
                new NotificationPreferenceViewModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: true,
                    channels: [NotificationChannelEnum::Email],
                ),
            ]),
            currentUserId: $user->getId(),
        );

        $this->assertCount(1, $result);
        $this->assertSame(NotificationTypeEnum::UserUpdated, $result[0]->type);
        $this->assertTrue($result[0]->enabled);
        $this->assertSame([NotificationChannelEnum::Email], $result[0]->channels);

        $persisted = $this->bed->findNotificationPreference($user->getId(), NotificationTypeEnum::UserUpdated);
        $this->assertNotNull($persisted);
        $this->assertTrue($persisted->isEmailEnabled());
        $this->assertFalse($persisted->isSmsEnabled());
    }

    public function testCreatesOverrideWhenPreferenceMissing(): void
    {
        $user = $this->bed->createUser(
            email: 'john@example.com',
            withDefaultNotificationPreferences: false,
        );
        $updateNotificationPreferences = $this->bed->get(NotificationUpdateUseCase::class);

        $result = $updateNotificationPreferences->execute(
            model: new UpdateNotificationPreferencesModel([
                new NotificationPreferenceViewModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: false,
                    channels: [NotificationChannelEnum::Email],
                ),
            ]),
            currentUserId: $user->getId(),
        );

        $this->assertCount(1, $result);
        $this->assertFalse($result[0]->enabled);
        $this->assertSame([NotificationChannelEnum::Email], $result[0]->channels);

        $persisted = $this->bed->findNotificationPreference($user->getId(), NotificationTypeEnum::UserUpdated);
        $this->assertNotNull($persisted);
        $this->assertFalse($persisted->isEnabled());
        $this->assertTrue($persisted->isEmailEnabled());
        $this->assertFalse($persisted->isSmsEnabled());
    }

    public function testThrowsWhenTypeIsTransactional(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $updateNotificationPreferences = $this->bed->get(NotificationUpdateUseCase::class);

        $this->expectException(ValidationException::class);

        $updateNotificationPreferences->execute(
            model: new UpdateNotificationPreferencesModel([
                new NotificationPreferenceViewModel(
                    type: NotificationTypeEnum::UserRegistered,
                    enabled: false,
                    channels: [],
                ),
            ]),
            currentUserId: $user->getId(),
        );
    }

    public function testAppliesLastEntryWhenTypeRepeats(): void
    {
        $user = $this->bed->createUser(
            email: 'john@example.com',
            withDefaultNotificationPreferences: false,
        );
        $updateNotificationPreferences = $this->bed->get(NotificationUpdateUseCase::class);

        $result = $updateNotificationPreferences->execute(
            model: new UpdateNotificationPreferencesModel([
                new NotificationPreferenceViewModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: false,
                    channels: [NotificationChannelEnum::Email],
                ),
                new NotificationPreferenceViewModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: true,
                    channels: [NotificationChannelEnum::Email, NotificationChannelEnum::Sms],
                ),
            ]),
            currentUserId: $user->getId(),
        );

        $this->assertCount(1, $result);
        $this->assertSame(NotificationTypeEnum::UserUpdated, $result[0]->type);
        $this->assertTrue($result[0]->enabled);
        $this->assertSame([NotificationChannelEnum::Email, NotificationChannelEnum::Sms], $result[0]->channels);

        $persisted = $this->bed->findNotificationPreference($user->getId(), NotificationTypeEnum::UserUpdated);
        $this->assertNotNull($persisted);
        $this->assertTrue($persisted->isEnabled());
        $this->assertTrue($persisted->isEmailEnabled());
        $this->assertTrue($persisted->isSmsEnabled());
    }
}
