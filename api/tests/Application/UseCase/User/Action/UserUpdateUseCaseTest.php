<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Action;

use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\User\UnauthorizedUserAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Model\File\FileModel;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Action\UserRefreshModel;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\Model\User\UserLocationModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\UseCase\File\Action\FileDeleteUnreferencedUseCase;
use App\Application\UseCase\User\Action\UserDeleteUseCase;
use App\Application\UseCase\User\Action\UserLoginUseCase;
use App\Application\UseCase\User\Action\UserRefreshUseCase;
use App\Application\UseCase\User\Action\UserUpdateUseCase;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\PhoneVo;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Model\AssertsUserModelTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

final class UserUpdateUseCaseTest extends DatabaseTestCase
{
    use AssertsUserModelTrait;
    use AssertMessengerTrait;

    public function testUpdatesOwnProfile(): void
    {
        $user = $this->bed->createUser(
            email: 'john@example.com',
            fname: 'John',
            lname: 'Doe',
            city: 'Paris',
        );
        $accountId = $this->bed->createOwnedAccount($user);

        $update = new UserUpdateModel(
            fname: 'Jane',
            lname: 'Smith',
            location: new UserLocationModel(city: 'Berlin'),
            avatarFileId: $user->getAvatarFileId(),
            phone: new PhoneVo('+79001234567'),
        );

        $updateUser = $this->bed->get(UserUpdateUseCase::class);

        $result = $updateUser->execute(
            $update,
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertSame($update->fname, $result->fname);
        $this->assertSame($update->lname, $result->lname);
        $this->assertSame($update->location?->city, $result->location?->city);
        $this->assertSame($user->getEmail()->toString(), $result->email);
        $this->assertSame('+79001234567', $result->phone);

        $this->bed->clear();
        $persisted = $this->bed->findUserById($user->getId());
        $this->assertNotNull($persisted);
        $this->assertUserModelMatches($persisted, $result);

        $this->bed->relayOutbox();

        $this->assertDispatched(
            UserUpdatedEvent::class,
            predicate: static fn (UserUpdatedEvent $event): bool => $event->userId === $user->getId()
                && $event->accountId === $accountId,
        );
    }

    public function testClearsOptionalFields(): void
    {
        $user = $this->bed->createUser(
            email: 'john@example.com',
            fname: 'John',
            lname: 'Doe',
            city: 'Paris',
        );
        $accountId = $this->bed->createOwnedAccount($user);

        $update = new UserUpdateModel(
            fname: null,
            lname: null,
            location: null,
            avatarFileId: null,
        );

        $updateUser = $this->bed->get(UserUpdateUseCase::class);

        $result = $updateUser->execute(
            $update,
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->assertNull($result->fname);
        $this->assertNull($result->lname);
        $this->assertNull($result->location);
    }

    public function testReplacingAvatarDeletesOldFile(): void
    {
        $user = $this->bed->createUser(email: 'avatar@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $oldFile = $this->bed->uploadTmpImage($accountId, $user->getId());
        $newFile = $this->bed->uploadTmpImage($accountId, $user->getId());
        $updateUser = $this->bed->get(UserUpdateUseCase::class);

        $updateUser->execute(
            new UserUpdateModel(
                fname: $user->getFname(),
                lname: $user->getLname(),
                avatarFileId: $oldFile->id,
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );
        $updateUser->execute(
            new UserUpdateModel(
                fname: $user->getFname(),
                lname: $user->getLname(),
                avatarFileId: $newFile->id,
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($oldFile->id);

        $this->bed->clear();
        self::assertNull($this->bed->findFileById($oldFile->id));
        self::assertNotNull($this->bed->findFileById($newFile->id));

        $storage = $this->bed->get(FileStorageInterface::class);
        $this->bed->relayOutbox();
        self::assertTrue($storage->exists(FileModel::storageKey($oldFile->id)));
        self::assertTrue($storage->exists(FileModel::storageKey($newFile->id)));
    }

    public function testUpdatesPassword(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->bed->createOwnedAccount($user);

        $updateUser = $this->bed->get(UserUpdateUseCase::class);

        $updateUser->execute(
            new UserUpdateModel(
                fname: $user->getFname(),
                lname: $user->getLname(),
                password: 'new-secret123',
                avatarFileId: $user->getAvatarFileId(),
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $loginUser = $this->bed->get(UserLoginUseCase::class);
        $loginResult = $loginUser->execute(new UserLoginModel(
            email: new EmailVo('john@example.com'),
            password: 'new-secret123',
        ));

        $this->assertNotSame('', $loginResult->token);
        $this->assertSame($accountId, $loginResult->accountId);
    }

    public function testPasswordChangeRollsBackWhenFlushFails(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $userId = $user->getId();
        $originalHash = $user->getPasswordHash();
        $created = $this->bed->run(
            fn () => $this->bed->get(RefreshTokenService::class)->create($userId, $accountId),
        );

        $entityManager = $this->bed->get(EntityManagerInterface::class);
        $entityManager->getEventManager()->addEventListener(Events::postFlush, new class($userId) {
            public function __construct(private string $userId)
            {
            }

            public function postFlush(PostFlushEventArgs $args): void
            {
                $entity = $args->getObjectManager()->find(UserEntity::class, Uuid::fromString($this->userId));

                if ($entity instanceof UserEntity) {
                    $entity->setFname('rollback-marker');
                }

                throw new RuntimeException('forced rollback');
            }
        });

        try {
            $this->bed->get(UserUpdateUseCase::class)->execute(
                new UserUpdateModel(
                    fname: $user->getFname(),
                    lname: $user->getLname(),
                    password: 'new-secret123',
                    avatarFileId: $user->getAvatarFileId(),
                ),
                userId: $userId,
                currentUserId: $userId,
                accountId: $accountId,
            );
            $this->fail('Password change must fail so the transaction can roll back.');
        } catch (RuntimeException $exception) {
            $this->assertSame('forced rollback', $exception->getMessage());
        }

        self::ensureKernelShutdown();
        self::bootKernel();
        $this->bed = TestBed::create(static::getContainer());

        $persisted = $this->bed->findUserById($userId);
        $this->assertNotNull($persisted);
        $this->assertSame($originalHash, $persisted->getPasswordHash());

        $refreshed = $this->bed->get(UserRefreshUseCase::class)->execute(
            new UserRefreshModel(refreshToken: $created->token),
        );
        $this->assertNotSame('', $refreshed->token);
        $this->assertSame($accountId, $refreshed->accountId);
    }

    public function testThrowsWhenUserNotFound(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');

        $updateUser = $this->bed->get(UserUpdateUseCase::class);

        $this->expectException(UserNotFoundException::class);

        $updateUser->execute(
            new UserUpdateModel(
                fname: 'Jane',
                lname: $user->getLname(),
                avatarFileId: $user->getAvatarFileId(),
            ),
            userId: UidUtils::nil(),
            currentUserId: UidUtils::nil(),
            accountId: UidUtils::generateString(),
        );
    }

    public function testThrowsWhenUpdatingAnotherUser(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $other = $this->bed->createUser(email: 'other@example.com');

        $updateUser = $this->bed->get(UserUpdateUseCase::class);

        $this->expectException(UnauthorizedUserAccessException::class);

        $updateUser->execute(
            new UserUpdateModel(
                fname: 'Hacked',
                lname: $user->getLname(),
                avatarFileId: $user->getAvatarFileId(),
            ),
            userId: $user->getId(),
            currentUserId: $other->getId(),
            accountId: UidUtils::generateString(),
        );
    }

    public function testDeniesForeignUserBeforeCheckingExistence(): void
    {
        $updateUser = $this->bed->get(UserUpdateUseCase::class);

        $this->expectException(UnauthorizedUserAccessException::class);

        $updateUser->execute(
            new UserUpdateModel(fname: 'Jane', lname: null),
            userId: UidUtils::nil(),
            currentUserId: UidUtils::generateString(),
            accountId: UidUtils::generateString(),
        );
    }

    public function testThrowsWhenUpdatingSoftDeletedUser(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $userId = $user->getId();
        $updateUser = $this->bed->get(UserUpdateUseCase::class);

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $userId,
            currentUserId: $userId,
            accountId: $accountId,
        );

        $this->expectException(UserNotFoundException::class);

        $updateUser->execute(
            new UserUpdateModel(
                fname: 'Jane',
                lname: $user->getLname(),
                avatarFileId: $user->getAvatarFileId(),
            ),
            userId: $userId,
            currentUserId: $userId,
            accountId: $accountId,
        );
    }

    public function testKeepsEmailUnchanged(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $accountId = $this->bed->createOwnedAccount($user);

        $result = $this->bed->get(UserUpdateUseCase::class)->execute(
            new UserUpdateModel(
                fname: 'Jane',
                lname: $user->getLname(),
                avatarFileId: $user->getAvatarFileId(),
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        self::assertSame('john@example.com', $result->email);

        $this->bed->clear();
        $persisted = $this->bed->findUserById($user->getId());
        self::assertNotNull($persisted);
        self::assertSame('john@example.com', $persisted->getEmail()->toString());
    }

    public function testSetsAvatarFile(): void
    {
        $user = $this->bed->createUser(email: 'avatar-global@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'A');
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());

        $result = $this->bed->get(UserUpdateUseCase::class)->execute(
            new UserUpdateModel(
                fname: $user->getFname(),
                lname: $user->getLname(),
                avatarFileId: $file->id,
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        self::assertSame($file->id, $result->avatar?->id);
        $this->bed->clear();
        $storedUser = $this->bed->findUserById($user->getId());
        self::assertSame($file->id, $storedUser?->avatarFileId);
    }

    public function testSkipsForeignAvatarOwnerCheckWhenAvatarIsUnchanged(): void
    {
        $user = $this->bed->createUser(email: 'keep-foreign-avatar@example.com');
        $accountId = $this->bed->createOwnedAccount($user);
        $otherUser = $this->bed->createUser(email: 'other@example.com');
        $this->bed->addAccountMember($accountId, $otherUser->getId());
        $foreignFile = $this->bed->uploadTmpImage($accountId, $otherUser->getId());
        $this->bed->run(fn () => $this->bed->userRepository()->update($user->withProfile(
            fname: $user->getFname(),
            lname: $user->getLname(),
            email: $user->getEmail(),
            passwordHash: $user->getPasswordHash(),
            city: $user->getCity(),
            avatarFileId: $foreignFile->id,
            phone: $user->getPhone(),
        )));

        $result = $this->bed->get(UserUpdateUseCase::class)->execute(
            new UserUpdateModel(
                fname: 'Jane',
                lname: $user->getLname(),
                avatarFileId: $foreignFile->id,
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        self::assertSame('Jane', $result->fname);
        self::assertSame($foreignFile->id, $result->avatar?->id);

        $this->bed->clear();
        self::assertSame($foreignFile->id, $this->bed->findUserById($user->getId())?->avatarFileId);
    }

    public function testRejectsSoftDeletedAvatarFileBeforeUpdate(): void
    {
        $user = $this->bed->createUser(email: 'avatar-deleted@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'A');
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $this->bed->run(fn () => $this->bed->fileRepository()->delete($file));

        try {
            $this->bed->get(UserUpdateUseCase::class)->execute(
                new UserUpdateModel(
                    fname: $user->getFname(),
                    lname: $user->getLname(),
                    avatarFileId: $file->id,
                ),
                userId: $user->getId(),
                currentUserId: $user->getId(),
                accountId: $accountId,
            );
            self::fail('Avatar pointing to a deleted file must be rejected.');
        } catch (FileNotFoundException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }

        $this->bed->clear();
        self::assertNull($this->bed->findUserById($user->getId())?->avatarFileId);
    }

    public function testAllowsAvatarFileAttachedToAsset(): void
    {
        $user = $this->bed->createUser(email: 'avatar-attached@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'A');
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Attached asset',
            imageFileIds: [$file->id],
        );

        $this->bed->get(UserUpdateUseCase::class)->execute(
            new UserUpdateModel(
                fname: $user->getFname(),
                lname: $user->getLname(),
                avatarFileId: $file->id,
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );

        $this->bed->clear();
        self::assertSame($file->id, $this->bed->findUserById($user->getId())?->avatarFileId);
        self::assertSame([$file->id], $this->bed->assetImageLink()->listImageFileIds($asset->id));
    }

    public function testAllowsAvatarFileFromAnotherOwnAccount(): void
    {
        $user = $this->bed->createUser(email: 'avatar-other-account@example.com');
        $accountA = $this->bed->createOwnedAccount($user, 'A');
        $accountB = $this->bed->createAccountFor($user->getId(), 'B');
        $file = $this->bed->uploadTmpImage($accountB, $user->getId());

        $this->bed->get(UserUpdateUseCase::class)->execute(
            new UserUpdateModel(
                fname: $user->getFname(),
                lname: $user->getLname(),
                avatarFileId: $file->id,
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountA,
        );

        $this->bed->clear();
        self::assertSame($file->id, $this->bed->findUserById($user->getId())?->avatarFileId);
    }

    public function testEmitsAccountScopedUpdatedEvent(): void
    {
        $user = $this->bed->createUser(email: 'event-account@example.com');
        $accountId = $this->bed->createOwnedAccount($user, 'A');

        $this->bed->get(UserUpdateUseCase::class)->execute(
            new UserUpdateModel(
                fname: 'Updated',
                lname: $user->getLname(),
                avatarFileId: $user->getAvatarFileId(),
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
            accountId: $accountId,
        );
        $this->bed->relayOutbox();

        $this->assertDispatched(
            UserUpdatedEvent::class,
            predicate: static fn (UserUpdatedEvent $event): bool => $event->userId === $user->getId()
                && $event->accountId === $accountId,
        );
    }
}
