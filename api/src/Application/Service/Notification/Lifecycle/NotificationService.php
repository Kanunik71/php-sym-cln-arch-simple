<?php

declare(strict_types=1);

namespace App\Application\Service\Notification\Lifecycle;

use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Exception\Notification\NotificationPreferencesNotFoundException;
use App\Application\Model\User\UserModel;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Notification\MailerInterface;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\Notification\NotificationTemplateRendererInterface;
use App\Application\Port\Notification\SmsSenderInterface;
use App\Application\Port\User\UserRepositoryInterface;
use Psr\Log\LoggerInterface;

final readonly class NotificationService
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private AccountRepositoryInterface $accountRepository,
        private NotificationPreferenceRepositoryInterface $preferenceRepository,
        private NotificationTemplateRendererInterface $templateRenderer,
        private MailerInterface $mailer,
        private SmsSenderInterface $smsSender,
        private LoggerInterface $logger,
    ) {
    }

    public function notify(string $userId, NotificationTypeEnum $type, ?string $accountId = null): void
    {
        $user = $this->userRepository->findById($userId);

        if ($user === null) {
            // Job path: the user was deleted between the event and the handler — nothing to send.
            $this->logger->info('Skipping notification: user not found.', [
                'userId' => $userId,
                'accountId' => $accountId,
                'type' => $type->value,
            ]);

            return;
        }

        $channels = $this->resolveChannels($user, $type, $accountId);

        if ($channels === []) {
            return;
        }

        $vars = [
            'fname' => $user->getFname() ?? '',
            'lname' => $user->getLname() ?? '',
            'email' => $user->getEmail()->toString(),
        ];

        foreach ($channels as $channel) {
            $rendered = $this->templateRenderer->render($type, $channel, $vars);

            match ($channel) {
                NotificationChannelEnum::Email => $this->mailer->send(
                    to: $user->getEmail()->toString(),
                    subject: $rendered->subject ?? '',
                    body: $rendered->body,
                ),
                NotificationChannelEnum::Sms => $this->sendSms($user, $rendered->body),
            };
        }
    }

    /** @return list<NotificationChannelEnum> */
    private function resolveChannels(UserModel $user, NotificationTypeEnum $type, ?string $accountId): array
    {
        if ($type->isTransactional()) {
            return [NotificationChannelEnum::Email];
        }

        if (
            $accountId === null
            || $this->accountRepository->findActiveMembership($user->getId(), $accountId) === null
        ) {
            throw NotificationPreferencesNotFoundException::afterGet($user->getId());
        }

        $preferences = $this->preferenceRepository->findByOwnerId($user->getId(), $accountId)
            ?? throw NotificationPreferencesNotFoundException::afterGet($user->getId());

        $preference = $preferences->preferenceFor($type);

        if (!$preference->enabled) {
            return [];
        }

        $channels = [];

        foreach ($preference->channels as $channel) {
            if ($channel === NotificationChannelEnum::Sms && $user->getPhone() === null) {
                $this->logger->warning('Skipping SMS notification: user has no phone.', [
                    'userId' => $user->getId(),
                    'accountId' => $accountId,
                    'type' => $type->value,
                ]);

                continue;
            }

            $channels[] = $channel;
        }

        return $channels;
    }

    private function sendSms(UserModel $user, string $body): void
    {
        $phone = $user->getPhone();

        if ($phone === null) {
            return;
        }

        $this->smsSender->send($phone->toString(), $body);
    }
}
