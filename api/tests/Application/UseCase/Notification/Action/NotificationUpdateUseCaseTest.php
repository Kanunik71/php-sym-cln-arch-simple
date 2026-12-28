<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Notification\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Exception\Notification\NotificationPreferencesNotFoundException;
use App\Application\Exception\ValidationException;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Notification\Action\UpdateNotificationPreferencesModel;
use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Model\Notification\Read\NotificationPreferenceViewModel;
use App\Application\UseCase\Notification\Action\NotificationUpdateUseCase;
use App\Tests\DatabaseTestCase;

final class NotificationUpdateUseCaseTest extends DatabaseTestCase
{
    public function testUpdatesPreferences(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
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
            accountId: $accountId,
        );

        $this->assertCount(1, $result);
        $this->assertSame(NotificationTypeEnum::UserUpdated, $result[0]->type);
        $this->assertTrue($result[0]->enabled);
        $this->assertSame([NotificationChannelEnum::Email], $result[0]->channels);

        $persisted = $this->bed->notificationPreferenceRepository()->findByOwnerId($user->getId(), $accountId);
        $this->assertNotNull($persisted);
        $preference = $persisted->preferenceFor(NotificationTypeEnum::UserUpdated);
        $this->assertTrue($preference->enabled);
        $this->assertSame([NotificationChannelEnum::Email], $preference->channels);
    }

    public function testPreferencesAreScopedToAccount(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountA = $this->createAccountFor($user->getId());
        $accountB = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountA));
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountB));

        $this->bed->get(NotificationUpdateUseCase::class)->execute(
            model: new UpdateNotificationPreferencesModel([
                new NotificationPreferenceViewModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: false,
                    channels: [NotificationChannelEnum::Email],
                ),
            ]),
            currentUserId: $user->getId(),
            accountId: $accountA,
        );

        $persistedA = $this->bed->notificationPreferenceRepository()->findByOwnerId($user->getId(), $accountA);
        $persistedB = $this->bed->notificationPreferenceRepository()->findByOwnerId($user->getId(), $accountB);
        $this->assertNotNull($persistedA);
        $this->assertNotNull($persistedB);
        $this->assertFalse($persistedA->preferenceFor(NotificationTypeEnum::UserUpdated)->enabled);
        $this->assertTrue($persistedB->preferenceFor(NotificationTypeEnum::UserUpdated)->enabled);
        $this->assertSame(
            [NotificationChannelEnum::Email, NotificationChannelEnum::Sms],
            $persistedB->preferenceFor(NotificationTypeEnum::UserUpdated)->channels,
        );
    }

    public function testFillsMissingTypesWithCatalogDefaults(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $defaults = NotificationPreferencesModel::default($user->getId(), $accountId);
        $this->savePreferences(new NotificationPreferencesModel(
            id: $defaults->id,
            ownerId: $defaults->ownerId,
            accountId: $defaults->accountId,
            preferences: [],
            createdAt: $defaults->createdAt,
            updatedAt: $defaults->updatedAt,
        ));

        $result = $this->bed->get(NotificationUpdateUseCase::class)->execute(
            model: new UpdateNotificationPreferencesModel([
                new NotificationPreferenceViewModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: false,
                    channels: [NotificationChannelEnum::Email],
                ),
            ]),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertCount(1, $result);
        $this->assertFalse($result[0]->enabled);
        $this->assertSame([NotificationChannelEnum::Email], $result[0]->channels);

        $persisted = $this->bed->notificationPreferenceRepository()->findByOwnerId($user->getId(), $accountId);
        $this->assertNotNull($persisted);
        $this->assertArrayHasKey(NotificationTypeEnum::UserUpdated->value, $persisted->preferences);
        $this->assertFalse($persisted->preferenceFor(NotificationTypeEnum::UserUpdated)->enabled);
    }

    public function testFillsMissingTypesWithCatalogDefaultsOnEmptySnapshot(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $defaults = NotificationPreferencesModel::default($user->getId(), $accountId);
        $this->savePreferences(new NotificationPreferencesModel(
            id: $defaults->id,
            ownerId: $defaults->ownerId,
            accountId: $defaults->accountId,
            preferences: [],
            createdAt: $defaults->createdAt,
            updatedAt: $defaults->updatedAt,
        ));

        $this->bed->get(NotificationUpdateUseCase::class)->execute(
            model: new UpdateNotificationPreferencesModel([]),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $persisted = $this->bed->notificationPreferenceRepository()->findByOwnerId($user->getId(), $accountId);
        $this->assertNotNull($persisted);
        $this->assertArrayHasKey(NotificationTypeEnum::UserUpdated->value, $persisted->preferences);
        $preference = $persisted->preferences[NotificationTypeEnum::UserUpdated->value];
        $this->assertTrue($preference->enabled);
        $this->assertSame([NotificationChannelEnum::Email, NotificationChannelEnum::Sms], $preference->channels);
    }

    public function testKeepsUnsentPreferences(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(
            NotificationPreferencesModel::default($user->getId(), $accountId)->withPreference(
                new NotificationPreferenceModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: false,
                    channels: [NotificationChannelEnum::Email],
                ),
            ),
        );

        $result = $this->bed->get(NotificationUpdateUseCase::class)->execute(
            model: new UpdateNotificationPreferencesModel([]),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertCount(1, $result);
        $this->assertFalse($result[0]->enabled);
        $this->assertSame([NotificationChannelEnum::Email], $result[0]->channels);

        $persisted = $this->bed->notificationPreferenceRepository()->findByOwnerId($user->getId(), $accountId);
        $this->assertNotNull($persisted);
        $this->assertFalse($persisted->preferenceFor(NotificationTypeEnum::UserUpdated)->enabled);
        $this->assertSame(
            [NotificationChannelEnum::Email],
            $persisted->preferenceFor(NotificationTypeEnum::UserUpdated)->channels,
        );
    }

    public function testNormalizesChannels(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));

        $result = $this->bed->get(NotificationUpdateUseCase::class)->execute(
            model: new UpdateNotificationPreferencesModel([
                new NotificationPreferenceViewModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: true,
                    channels: [
                        NotificationChannelEnum::Sms,
                        NotificationChannelEnum::Email,
                        NotificationChannelEnum::Sms,
                    ],
                ),
            ]),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertCount(1, $result);
        $this->assertSame(
            [NotificationChannelEnum::Email, NotificationChannelEnum::Sms],
            $result[0]->channels,
        );
    }

    public function testThrowsWhenTypeIsTransactional(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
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
            accountId: $accountId,
        );
    }

    public function testAppliesLastEntryWhenTypeRepeats(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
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
            accountId: $accountId,
        );

        $this->assertCount(1, $result);
        $this->assertSame(NotificationTypeEnum::UserUpdated, $result[0]->type);
        $this->assertTrue($result[0]->enabled);
        $this->assertSame([NotificationChannelEnum::Email, NotificationChannelEnum::Sms], $result[0]->channels);

        $persisted = $this->bed->notificationPreferenceRepository()->findByOwnerId($user->getId(), $accountId);
        $this->assertNotNull($persisted);
        $preference = $persisted->preferenceFor(NotificationTypeEnum::UserUpdated);
        $this->assertTrue($preference->enabled);
        $this->assertSame([NotificationChannelEnum::Email, NotificationChannelEnum::Sms], $preference->channels);
    }

    public function testThrowsWhenSnapshotMissing(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $updateNotificationPreferences = $this->bed->get(NotificationUpdateUseCase::class);

        $this->expectException(NotificationPreferencesNotFoundException::class);

        $updateNotificationPreferences->execute(
            model: new UpdateNotificationPreferencesModel([
                new NotificationPreferenceViewModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: false,
                    channels: [],
                ),
            ]),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );
    }

    private function createAccountFor(string $userId): string
    {
        $accounts = $this->bed->accountRepository();
        $account = $this->bed->run(
            fn (): AccountModel => $accounts->save(AccountModel::create('Account', $userId)),
        );
        $this->bed->run(
            fn (): AccountMemberModel => $accounts->addMember(
                AccountMemberModel::create($account->id, $userId, AccountRoleEnum::Owner),
            ),
        );

        return $account->id;
    }

    private function savePreferences(NotificationPreferencesModel $preferences): void
    {
        $this->bed->run(
            fn (): NotificationPreferencesModel => $this->bed->notificationPreferenceRepository()->save($preferences),
        );
    }
}
