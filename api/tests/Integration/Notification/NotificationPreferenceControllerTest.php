<?php

declare(strict_types=1);

namespace App\Tests\Integration\Notification;

use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Notification\Action\UpdateNotificationPreferencesModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Model\Notification\Read\NotificationPreferenceViewModel;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Tests\AuthenticatedWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class NotificationPreferenceControllerTest extends AuthenticatedWebTestCase
{
    public function testGetPreferencesReturnsOk(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'GET',
            '/api/users/me/notification-preferences',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testUpdatePreferencesReturnsOk(): void
    {
        $this->createAuthenticatedClient();

        $payload = (new UpdateNotificationPreferencesModel([
            new NotificationPreferenceViewModel(
                type: NotificationTypeEnum::UserUpdated,
                enabled: true,
                channels: [NotificationChannelEnum::Email],
            ),
        ]))->toArray();

        $this->requestRawJson(
            $this->client,
            'PUT',
            '/api/users/me/notification-preferences',
            $payload,
            $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testUpdatePreferencesRejectsTransactionalType(): void
    {
        $this->createAuthenticatedClient();

        $payload = (new UpdateNotificationPreferencesModel([
            new NotificationPreferenceViewModel(
                type: NotificationTypeEnum::UserRegistered,
                enabled: false,
                channels: [],
            ),
        ]))->toArray();

        $this->requestRawJson(
            $this->client,
            'PUT',
            '/api/users/me/notification-preferences',
            $payload,
            $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
    }

    public function testGetPreferencesReturnsInternalErrorWhenSnapshotMissing(): void
    {
        $this->createAuthenticatedClient();
        $userId = $this->demoUser->getId();
        $accountId = $this->bed->accountRepository()->listViewsByUserId($userId)[0]->id;
        $this->bed->run(
            fn () => $this->bed->notificationPreferenceRepository()->deleteByOwnerIdAndAccountId($userId, $accountId),
        );

        $this->client->request(
            'GET',
            '/api/users/me/notification-preferences',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->client->getResponse()->getStatusCode());
        $this->assertSame(
            ErrorCodeEnum::NotificationPreferencesNotFound,
            $this->decodeErrorModel($this->client)->codeId,
        );
    }

    public function testPreferencesAreScopedToCurrentAccount(): void
    {
        $this->createAuthenticatedClient();
        $accountB = $this->bed->createAccountFor($this->demoUser->getId(), 'B');
        $this->bed->run(fn () => $this->bed->notificationPreferenceRepository()->save(
            NotificationPreferencesModel::default($this->demoUser->getId(), $accountB),
        ));

        $payload = (new UpdateNotificationPreferencesModel([
            new NotificationPreferenceViewModel(
                type: NotificationTypeEnum::UserUpdated,
                enabled: false,
                channels: [NotificationChannelEnum::Email],
            ),
        ]))->toArray();

        $this->requestRawJson(
            $this->client,
            'PUT',
            '/api/users/me/notification-preferences',
            $payload,
            $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $this->client->request(
            'GET',
            '/api/users/me/notification-preferences',
            server: $this->demoAuthorizedServer(),
        );
        self::assertTrue($this->client->getResponse()->isSuccessful());
        $preferencesA = $this->decodeModelList($this->client, NotificationPreferenceViewModel::class);
        $userUpdatedA = $this->findPreference($preferencesA, NotificationTypeEnum::UserUpdated);
        self::assertFalse($userUpdatedA->enabled);
        self::assertSame([NotificationChannelEnum::Email], $userUpdatedA->channels);

        $this->requestJson(
            $this->client,
            'POST',
            '/api/auth/login',
            (new UserLoginModel(
                email: $this->demoUser->getEmail(),
                password: 'secret123',
                accountId: $accountB,
            ))->toArray(),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $tokenB = $this->decodeModel($this->client, UserLoginSuccessModel::class)->token;

        $this->client->request(
            'GET',
            '/api/users/me/notification-preferences',
            server: $this->authorizedServer($tokenB),
        );
        self::assertTrue($this->client->getResponse()->isSuccessful());
        $preferencesB = $this->decodeModelList($this->client, NotificationPreferenceViewModel::class);
        $userUpdatedB = $this->findPreference($preferencesB, NotificationTypeEnum::UserUpdated);
        self::assertTrue($userUpdatedB->enabled);
        self::assertSame(
            [NotificationChannelEnum::Email, NotificationChannelEnum::Sms],
            $userUpdatedB->channels,
        );
    }

    public function testRequiresAuthentication(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request('GET', '/api/users/me/notification-preferences');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    /**
     * @param list<NotificationPreferenceViewModel> $preferences
     */
    private function findPreference(
        array $preferences,
        NotificationTypeEnum $type,
    ): NotificationPreferenceViewModel {
        foreach ($preferences as $preference) {
            if ($preference->type === $type) {
                return $preference;
            }
        }

        self::fail(sprintf('Preference "%s" not found.', $type->value));
    }
}
