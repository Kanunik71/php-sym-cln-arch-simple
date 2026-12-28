<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Notification\Lifecycle;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Exception\Notification\NotificationPreferencesNotFoundException;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Port\Notification\MailerInterface;
use App\Application\Port\Notification\NotificationTemplateRendererInterface;
use App\Application\Port\Notification\SmsSenderInterface;
use App\Application\Service\Notification\Lifecycle\NotificationService;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

final class NotificationServiceTest extends DatabaseTestCase
{
    public function testUserRegisteredAlwaysSendsEmail(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $mailer = new RecordingMailer();
        $sms = new RecordingSmsSender();

        $this->createService($mailer, $sms)->notify($user->getId(), NotificationTypeEnum::UserRegistered);

        $this->assertCount(1, $mailer->sent);
        $this->assertSame('john@example.com', $mailer->sent[0]['to']);
        $this->assertNotSame('', $mailer->sent[0]['subject']);
        $this->assertSame([], $sms->sent);
    }

    public function testUserUpdatedRespectsPreferencesAndSkipsSmsWithoutPhone(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
        $mailer = new RecordingMailer();
        $sms = new RecordingSmsSender();

        $this->createService($mailer, $sms)->notify(
            $user->getId(),
            NotificationTypeEnum::UserUpdated,
            $accountId,
        );

        $this->assertCount(1, $mailer->sent);
        $this->assertSame([], $sms->sent);
    }

    public function testUserUpdatedSendsSmsWhenPhonePresent(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com', phone: '+79001234567');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
        $mailer = new RecordingMailer();
        $sms = new RecordingSmsSender();

        $this->createService($mailer, $sms)->notify(
            $user->getId(),
            NotificationTypeEnum::UserUpdated,
            $accountId,
        );

        $this->assertCount(1, $mailer->sent);
        $this->assertCount(1, $sms->sent);
        $this->assertSame('+79001234567', $sms->sent[0]['to']);
    }

    public function testUserUpdatedUsesCatalogDefaultWhenKeyMissing(): void
    {
        $user = $this->bed->createUser(
            email: 'john@example.com',
            phone: '+79001234567',
        );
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
        $mailer = new RecordingMailer();
        $sms = new RecordingSmsSender();

        $this->createService($mailer, $sms)->notify(
            $user->getId(),
            NotificationTypeEnum::UserUpdated,
            $accountId,
        );

        $this->assertCount(1, $mailer->sent);
        $this->assertCount(1, $sms->sent);
        $this->assertSame('+79001234567', $sms->sent[0]['to']);
    }

    public function testUserUpdatedSkipsWhenDisabled(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com', phone: '+79001234567');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(
            NotificationPreferencesModel::default($user->getId(), $accountId)->withPreference(
                new NotificationPreferenceModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: false,
                    channels: [NotificationChannelEnum::Email, NotificationChannelEnum::Sms],
                ),
            ),
        );

        $mailer = new RecordingMailer();
        $sms = new RecordingSmsSender();

        $this->createService($mailer, $sms)->notify(
            $user->getId(),
            NotificationTypeEnum::UserUpdated,
            $accountId,
        );

        $this->assertSame([], $mailer->sent);
        $this->assertSame([], $sms->sent);
    }

    public function testUserUpdatedUsesPreferencesOfEventAccount(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com', phone: '+79001234567');
        $accountA = $this->createAccountFor($user->getId());
        $accountB = $this->createAccountFor($user->getId());
        $this->savePreferences(
            NotificationPreferencesModel::default($user->getId(), $accountA)->withPreference(
                new NotificationPreferenceModel(
                    type: NotificationTypeEnum::UserUpdated,
                    enabled: false,
                    channels: [NotificationChannelEnum::Email, NotificationChannelEnum::Sms],
                ),
            ),
        );
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountB));

        $mailer = new RecordingMailer();
        $sms = new RecordingSmsSender();
        $service = $this->createService($mailer, $sms);

        $service->notify($user->getId(), NotificationTypeEnum::UserUpdated, $accountB);

        $this->assertCount(1, $mailer->sent);
        $this->assertCount(1, $sms->sent);

        $mailer->sent = [];
        $sms->sent = [];
        $service->notify($user->getId(), NotificationTypeEnum::UserUpdated, $accountA);

        $this->assertSame([], $mailer->sent);
        $this->assertSame([], $sms->sent);
    }

    public function testThrowsWhenSnapshotMissing(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());

        $this->expectException(NotificationPreferencesNotFoundException::class);

        $this->createService(new RecordingMailer(), new RecordingSmsSender())
            ->notify($user->getId(), NotificationTypeEnum::UserUpdated, $accountId);
    }

    public function testThrowsWhenActiveUserIsNotAccountMember(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $owner = $this->bed->createUser(email: 'owner@example.com');
        $accountId = $this->createAccountFor($owner->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));

        $this->expectException(NotificationPreferencesNotFoundException::class);

        $this->createService(new RecordingMailer(), new RecordingSmsSender())
            ->notify($user->getId(), NotificationTypeEnum::UserUpdated, $accountId);
    }

    public function testSoftDeletedUserSkipsNotification(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
        $this->bed->run(fn () => $this->bed->userRepository()->delete($user));
        $mailer = new RecordingMailer();
        $sms = new RecordingSmsSender();

        $this->createService($mailer, $sms)->notify(
            $user->getId(),
            NotificationTypeEnum::UserUpdated,
            $accountId,
        );

        $this->assertSame([], $mailer->sent);
        $this->assertSame([], $sms->sent);
    }

    public function testUnknownUserSkipsNotification(): void
    {
        $mailer = new RecordingMailer();
        $sms = new RecordingSmsSender();

        $this->createService($mailer, $sms)->notify(
            UidUtils::nil(),
            NotificationTypeEnum::UserUpdated,
            UidUtils::nil(),
        );

        $this->assertSame([], $mailer->sent);
        $this->assertSame([], $sms->sent);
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

    private function createService(MailerInterface $mailer, SmsSenderInterface $sms): NotificationService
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
            smsSender: $sms,
            logger: $logger,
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
