<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Notification\Query;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Exception\Notification\NotificationPreferencesNotFoundException;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\UseCase\Notification\Query\NotificationQueryUseCase;
use App\Infrastructure\Persistence\Doctrine\Entity\UserNotificationPreferencesEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Tests\DatabaseTestCase;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

final class NotificationQueryUseCaseTest extends DatabaseTestCase
{
    public function testReturnsPreferences(): void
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
        $this->bed->clear();

        $result = $this->bed->get(NotificationQueryUseCase::class)->execute(
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertCount(1, $result);
        $this->assertSame(NotificationTypeEnum::UserUpdated, $result[0]->type);
        $this->assertFalse($result[0]->enabled);
        $this->assertSame([NotificationChannelEnum::Email], $result[0]->channels);
    }

    public function testReturnsCatalogDefaultWhenTypeMissingFromSnapshot(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $getNotificationPreferences = $this->bed->get(NotificationQueryUseCase::class);

        $defaults = NotificationPreferencesModel::default($user->getId(), $accountId);
        $this->savePreferences(new NotificationPreferencesModel(
            id: $defaults->id,
            ownerId: $defaults->ownerId,
            accountId: $defaults->accountId,
            preferences: [],
            createdAt: $defaults->createdAt,
            updatedAt: $defaults->updatedAt,
        ));

        $result = $getNotificationPreferences->execute(
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertCount(1, $result);
        $this->assertSame(NotificationTypeEnum::UserUpdated, $result[0]->type);
        $this->assertTrue($result[0]->enabled);
        $this->assertSame([NotificationChannelEnum::Email, NotificationChannelEnum::Sms], $result[0]->channels);
    }

    public function testIgnoresUnknownStoredTypes(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
        $this->setPreferencesRaw(
            $user->getId(),
            $accountId,
            '{"legacy_type": {"enabled": true, "channels": ["email"]}}',
            merge: true,
        );

        $result = $this->bed->get(NotificationQueryUseCase::class)->execute(
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertCount(1, $result);
        $this->assertSame(NotificationTypeEnum::UserUpdated, $result[0]->type);
    }

    public function testThrowsWhenSnapshotMissing(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());

        $this->expectException(NotificationPreferencesNotFoundException::class);

        $this->bed->get(NotificationQueryUseCase::class)->execute(
            currentUserId: $user->getId(),
            accountId: $accountId,
        );
    }

    #[DataProvider('malformedSnapshots')]
    public function testThrowsOnMalformedSnapshot(string $rawJson): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->createAccountFor($user->getId());
        $this->savePreferences(NotificationPreferencesModel::default($user->getId(), $accountId));
        $this->setPreferencesRaw($user->getId(), $accountId, $rawJson, merge: false);

        $this->expectException(LogicException::class);

        $this->bed->get(NotificationQueryUseCase::class)->execute(
            currentUserId: $user->getId(),
            accountId: $accountId,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function malformedSnapshots(): iterable
    {
        yield 'invalid nested shape' => ['{"user_updated": {"enabled": "yes", "channels": ["email"]}}'];
        yield 'boolean root' => ['true'];
        yield 'null root' => ['null'];
        yield 'string root' => ['"snapshot"'];
        yield 'non-empty list root' => ['[{"enabled": true, "channels": []}]'];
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

    private function setPreferencesRaw(string $ownerId, string $accountId, string $json, bool $merge): void
    {
        $this->bed->run(function () use ($ownerId, $accountId, $json, $merge): void {
            $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
            $platform = $connection->getDatabasePlatform();
            $value = $merge
                ? UserNotificationPreferencesEntity::COLUMN_PREFERENCES.' || CAST(:preferencesJson AS jsonb)'
                : 'CAST(:preferencesJson AS jsonb)';
            $sql = strtr(
                'UPDATE {table} SET {preferences} = '.$value.' WHERE {user_id} = :ownerId AND {account_id} = :accountId',
                [
                    '{table}' => UserNotificationPreferencesEntity::TABLE,
                    '{preferences}' => UserNotificationPreferencesEntity::COLUMN_PREFERENCES,
                    '{user_id}' => UserNotificationPreferencesEntity::COLUMN_USER_ID,
                    '{account_id}' => UserNotificationPreferencesEntity::COLUMN_ACCOUNT_ID,
                ],
            );
            $connection->executeStatement(
                $sql,
                [
                    'ownerId' => DoctrineUuidUtils::toDatabaseValue($ownerId, $platform),
                    'accountId' => DoctrineUuidUtils::toDatabaseValue($accountId, $platform),
                    'preferencesJson' => $json,
                ],
                [
                    'ownerId' => DoctrineUuidUtils::bindingType(),
                    'accountId' => DoctrineUuidUtils::bindingType(),
                    'preferencesJson' => ParameterType::STRING,
                ],
            );
        });
        $this->bed->clear();
    }
}
