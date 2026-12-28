<?php

declare(strict_types=1);

namespace App\Presentation\Controller\Notification;

use App\Application\Model\Notification\Action\UpdateNotificationPreferencesModel;
use App\Application\UseCase\Notification\Action\NotificationUpdateUseCase;
use App\Application\UseCase\Notification\Query\NotificationQueryUseCase;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/users/me/notification-preferences', name: 'notification_preferences_')]
#[IsGranted('ROLE_USER')]
#[IsGranted('ROLE_ACCOUNT')]
final class NotificationPreferenceController extends BaseController
{
    public function __construct(
        private readonly NotificationQueryUseCase $getNotificationPreferences,
        private readonly NotificationUpdateUseCase $updateNotificationPreferences,
    ) {
    }

    #[Route('', name: 'get', methods: ['GET'])]
    public function get(): JsonResponse
    {
        $preferences = $this->getNotificationPreferences->execute(
            currentUserId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($preferences);
    }

    #[Route('', name: 'update', methods: ['PUT'])]
    public function update(Request $request): JsonResponse
    {
        $preferences = $this->updateNotificationPreferences->execute(
            model: $this->parse(fn () => UpdateNotificationPreferencesModel::fromArray($this->requestPayload($request))),
            currentUserId: $this->getCurrentUserId(),
            accountId: $this->getCurrentAccountId(),
        );

        return $this->json($preferences);
    }
}
