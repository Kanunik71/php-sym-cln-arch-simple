<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Messaging\User\Handler;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Event\User\UserRegisteredEvent;
use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Exception\Notification\NotificationPreferencesNotFoundException;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Port\Notification\MailerInterface;
use App\Application\Port\Notification\NotificationTemplateRendererInterface;
use App\Application\Port\Notification\SmsSenderInterface;
use App\Application\Service\Notification\Lifecycle\NotificationService;
use App\Infrastructure\Messaging\User\Handler\UserRegisteredMessageHandler;
use App\Infrastructure\Messaging\User\Handler\UserUpdatedMessageHandler;
use App\Tests\DatabaseTestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * Infrastructure: the message handler calls the Application notification
 * service with the event user/account context; verified by the sent email.
 */
final class UserMessageHandlerTest extends DatabaseTestCase
{
    public function testRegisteredHandlerSendsTransactionalEmail(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $mailer = new RecordingMailer();

        $this->createHandler(UserRegisteredMessageHandler::class, $mailer)->__invoke(
            new UserRegisteredEvent(userId: $user->getId()),
        );

        $this->assertCount(1, $mailer->sent);
        $this->assertSame('john@example.com', $mailer->sent[0]['to']);
        $this->assertNotSame('', $mailer->sent[0]['subject']);
    }

    public function testRegisteredHandlerSendsEmailDespiteDisabledType(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(
            NotificationPreferencesModel::default($user->getId(), $accountId)->withPreference(
                new NotificationPreferenceModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: false,
                    channels: [],
                ),
            ),
        );
        $mailer = new RecordingMailer();

        $this->createHandler(UserRegisteredMessageHandler::class, $mailer)->__invoke(
            new UserRegisteredEvent(userId: $user->getId(), accountId: $accountId),
        );

        $this->assertCount(1, $mailer->sent);
    }

    public function testUpdatedHandlerSendsNotification(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
        $mailer = new RecordingMailer();

        $this->createHandler(UserUpdatedMessageHandler::class, $mailer)->__invoke(
            new UserUpdatedEvent(userId: $user->getId(), accountId: $accountId),
        );

        $this->assertCount(1, $mailer->sent);
        $this->assertSame('john@example.com', $mailer->sent[0]['to']);
    }

    public function testUpdatedHandlerSkipsNotificationWhenTypeDisabled(): void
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
        $mailer = new RecordingMailer();

        $this->createHandler(UserUpdatedMessageHandler::class, $mailer)->__invoke(
            new UserUpdatedEvent(userId: $user->getId(), accountId: $accountId),
        );

        $this->assertSame([], $mailer->sent);
    }

    public function testUpdatedHandlerUsesEventAccountPreferences(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountA = $this->createAccountFor($user->getId());
        $accountB = $this->createAccountFor($user->getId());
        $this->savePreferences(
            NotificationPreferencesModel::default($user->getId(), $accountA)->withPreference(
                new NotificationPreferenceModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: false,
                    channels: [NotificationChannelEnum::Email],
                ),
            ),
        );
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountB));
        $mailer = new RecordingMailer();
        $handler = $this->createHandler(UserUpdatedMessageHandler::class, $mailer);

        $handler->__invoke(new UserUpdatedEvent(userId: $user->getId(), accountId: $accountB));
        $this->assertCount(1, $mailer->sent);

        $handler->__invoke(new UserUpdatedEvent(userId: $user->getId(), accountId: $accountA));
        $this->assertCount(1, $mailer->sent);
    }

    public function testUpdatedHandlerSkipsDeletedUser(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
        $this->bed->run(fn () => $this->bed->userRepository()->delete($user));
        $mailer = new RecordingMailer();

        $this->createHandler(UserUpdatedMessageHandler::class, $mailer)->__invoke(
            new UserUpdatedEvent(userId: $user->getId(), accountId: $accountId),
        );

        $this->assertSame([], $mailer->sent);
    }

    public function testUpdatedHandlerFailsWhenPreferencesMissing(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $mailer = new RecordingMailer();

        $this->expectException(NotificationPreferencesNotFoundException::class);

        $this->createHandler(UserUpdatedMessageHandler::class, $mailer)->__invoke(
            new UserUpdatedEvent(userId: $user->getId(), accountId: $accountId),
        );
    }

    public function testRepeatedDeliverySendsAgain(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
        $mailer = new RecordingMailer();
        $handler = $this->createHandler(UserUpdatedMessageHandler::class, $mailer);

        $handler->__invoke(new UserUpdatedEvent(userId: $user->getId(), accountId: $accountId));
        $handler->__invoke(new UserUpdatedEvent(userId: $user->getId(), accountId: $accountId));

        $this->assertCount(2, $mailer->sent);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $handlerClass
     *
     * @return T
     */
    private function createHandler(string $handlerClass, MailerInterface $mailer): object
    {
        $notificationService = $this->createNotificationService($mailer);

        return new $handlerClass($notificationService);
    }

    private function createNotificationService(MailerInterface $mailer): NotificationService
    {
        $base = $this->bed->get(NotificationService::class);
        $ref = new ReflectionClass($base);

        /** @var NotificationTemplateRendererInterface $renderer */
        $renderer = $ref->getProperty('templateRenderer')->getValue($base);
        /** @var LoggerInterface $logger */
        $logger = $ref->getProperty('logger')->getValue($base);

        return new NotificationService(
            userRepository: $this->bed->userRepository(),
            accountRepository: $this->bed->accountRepository(),
            preferenceRepository: $this->bed->notificationPreferenceRepository(),
            templateRenderer: $renderer,
            mailer: $mailer,
            smsSender: new RecordingSmsSender(),
            logger: $logger,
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

final class RecordingMailer implements MailerInterface
{
    /** @var list<array{to: string, subject: string, body: string}> */
    public array $sent = [];

    public function send(string $to, string $subject, string $body): void
    {
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
    }
}

final class RecordingSmsSender implements SmsSenderInterface
{
    /** @var list<array{to: string, body: string}> */
    public array $sent = [];

    public function send(string $to, string $body): void
    {
        $this->sent[] = ['to' => $to, 'body' => $body];
    }
}
