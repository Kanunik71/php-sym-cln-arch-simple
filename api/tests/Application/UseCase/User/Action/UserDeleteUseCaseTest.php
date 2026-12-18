<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Action;

use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\User\UnauthorizedUserAccessException;
use App\Application\Exception\User\UserNotFoundException;
use App\Application\Model\Task\TaskUserModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\UseCase\User\Action\UserDeleteUseCase;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use RuntimeException;

final class UserDeleteUseCaseTest extends DatabaseTestCase
{
    public function testSoftDeletesOwnAccount(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $deletedUserId = $user->getId();

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $deletedUserId,
            currentUserId: $deletedUserId,
        );

        $this->bed->clear();
        $this->assertNull($this->bed->findUserById($deletedUserId));
        $this->assertContains(
            $deletedUserId,
            $this->bed->userRepository()->listDeletedIdsBatch(BatchUtils::FIRST_CURSOR, 10),
        );
    }

    public function testDeletesRefreshTokensAndKeepsOtherUsersTokens(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $other = $this->bed->createUser(email: 'other@example.com');
        $refreshTokens = $this->bed->get(RefreshTokenService::class);
        $repository = $this->bed->get(RefreshTokenRepositoryInterface::class);

        $own = $this->bed->run(fn () => $refreshTokens->create($user->getId()));
        $foreign = $this->bed->run(fn () => $refreshTokens->create($other->getId()));

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $user->getId(),
            currentUserId: $user->getId(),
        );

        $this->bed->clear();

        $this->assertNull($repository->findByHash(RefreshTokenService::hash($own->token)));
        $this->assertNotNull($repository->findByHash(RefreshTokenService::hash($foreign->token)));
    }

    public function testKeepsUserEntitiesForBackgroundCleanup(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $other = $this->bed->createUser(email: 'other@example.com');
        $deletedUserId = $user->getId();

        $task = $this->bed->createTask(
            ownerId: $other->getId(),
            name: 'Shared task',
            users: [
                TaskUserModel::create($deletedUserId, TaskUserStatusEnum::Initial),
                TaskUserModel::create($other->getId(), TaskUserStatusEnum::Initial),
            ],
        );
        $asset = $this->bed->createAssetForTask($task->getId(), $deletedUserId, 'Laptop', 999.99);
        $assetId = $asset->id;
        $taskId = $task->getId();

        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $deletedUserId,
            currentUserId: $deletedUserId,
        );

        $this->bed->clear();

        $this->assertNull($this->bed->findUserById($deletedUserId));
        $this->assertNotNull($this->bed->findAssetById($assetId));
        $this->assertNotNull($this->bed->findTaskById($taskId));
        $this->assertNotNull(
            $this->bed->findNotificationPreference($deletedUserId, NotificationTypeEnum::UserUpdated),
        );
    }

    public function testRollsBackWhenDeleteFails(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $userId = $user->getId();
        $refreshTokens = $this->bed->get(RefreshTokenService::class);
        $created = $this->bed->run(fn () => $refreshTokens->create($userId));
        $repository = $this->bed->get(RefreshTokenRepositoryInterface::class);

        $entityManager = $this->bed->get(EntityManagerInterface::class);
        $entityManager->getEventManager()->addEventListener(Events::postFlush, new class {
            public function postFlush(PostFlushEventArgs $args): void
            {
                throw new RuntimeException('forced rollback');
            }
        });

        try {
            $this->bed->get(UserDeleteUseCase::class)->execute(
                userId: $userId,
                currentUserId: $userId,
            );
            $this->fail('Delete must fail so the transaction can roll back.');
        } catch (RuntimeException $exception) {
            $this->assertSame('forced rollback', $exception->getMessage());
        }

        self::ensureKernelShutdown();
        self::bootKernel();
        $this->bed = TestBed::create(static::getContainer());

        $this->assertNotNull($this->bed->findUserById($userId));
        $this->assertNotNull($repository->findByHash(RefreshTokenService::hash($created->token)));
    }

    public function testThrowsWhenUserNotFound(): void
    {
        $deleteUser = $this->bed->get(UserDeleteUseCase::class);

        $this->expectException(UserNotFoundException::class);

        $deleteUser->execute(
            userId: UidUtils::nil(),
            currentUserId: UidUtils::nil(),
        );
    }

    public function testThrowsWhenDeletingAnotherUser(): void
    {
        $user = $this->bed->createUser(email: 'john@example.com');
        $other = $this->bed->createUser(email: 'other@example.com');

        $deleteUser = $this->bed->get(UserDeleteUseCase::class);

        $this->expectException(UnauthorizedUserAccessException::class);

        $deleteUser->execute(
            userId: $user->getId(),
            currentUserId: $other->getId(),
        );
    }

    public function testDeniesForeignUserBeforeCheckingExistence(): void
    {
        $deleteUser = $this->bed->get(UserDeleteUseCase::class);

        $this->expectException(UnauthorizedUserAccessException::class);

        $deleteUser->execute(
            userId: UidUtils::nil(),
            currentUserId: UidUtils::generateString(),
        );
    }
}
