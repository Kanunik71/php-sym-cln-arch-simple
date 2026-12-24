<?php

declare(strict_types=1);

namespace App\Tests\Integration\Notification;

use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Notification\Action\UpdateNotificationPreferencesModel;
use App\Application\Model\Notification\Read\NotificationPreferenceViewModel;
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
        $this->bed->run(fn () => $this->bed->notificationPreferenceRepository()->deleteByOwnerId($userId));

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

    public function testRequiresAuthentication(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request('GET', '/api/users/me/notification-preferences');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }
}
