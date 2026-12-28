<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\TestBed;

use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Model\User\UserModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\PhoneVo;
use App\Shared\Utils\UidUtils;
use App\Tests\Support\TestBed;
use DateTimeImmutable;

trait UserTestBedTrait
{
    public function userRepository(): UserRepositoryInterface
    {
        return $this->users;
    }

    public function refreshTokenRepository(): RefreshTokenRepositoryInterface
    {
        return $this->refreshTokens;
    }

    public function notificationPreferenceRepository(): NotificationPreferenceRepositoryInterface
    {
        return $this->notificationPreferences;
    }

    public function createUser(
        ?string $email = null,
        ?string $password = null,
        ?string $fname = null,
        ?string $lname = null,
        ?string $city = null,
        ?string $id = null,
        ?string $passwordHash = null,
        ?DateTimeImmutable $createdAt = null,
        ?string $phone = null,
        ?string $lastAccountId = null,
    ): UserModel {
        $now = $createdAt ?? new DateTimeImmutable();
        $user = new UserModel(
            id: $id ?? UidUtils::generateString(),
            fname: $fname,
            lname: $lname,
            email: new EmailVo($email ?? ('user-'.UidUtils::generateString().'@example.com')),
            passwordHash: $passwordHash ?? $this->passwordHasher->hash($password ?? TestBed::DEMO_PASSWORD),
            createdAt: $now,
            updatedAt: $now,
            city: $city,
            phone: $phone !== null ? new PhoneVo($phone) : null,
            lastAccountId: $lastAccountId,
        );

        return $this->run(fn (): UserModel => $this->users->save($user));
    }

    public function createOwnedAccount(UserModel $user, string $name = 'Account'): string
    {
        $accountId = $this->createAccountFor($user->id, $name);
        $this->run(fn (): NotificationPreferencesModel => $this->notificationPreferences->save(
            NotificationPreferencesModel::default($user->id, $accountId),
        ));
        $this->run(function () use ($user, $accountId): void {
            $this->users->updateLastAccountId($user->id, $accountId);
        });

        return $accountId;
    }

    public function findUserByEmail(string $email): ?UserModel
    {
        return $this->users->findByEmail(new EmailVo($email));
    }

    public function findUserById(string $id): ?UserModel
    {
        return $this->users->findById($id);
    }

    public function findNotificationPreferences(string $ownerId, string $accountId): ?NotificationPreferencesModel
    {
        return $this->notificationPreferences->findByOwnerId($ownerId, $accountId);
    }
}
