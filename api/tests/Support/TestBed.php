<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\Model\User\UserModel;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Asset\AssetImageLinkInterface;
use App\Application\Port\Asset\AssetRepositoryInterface;
use App\Application\Port\Asset\AssetTaskLinkInterface;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\Port\Notification\NotificationPreferenceRepositoryInterface;
use App\Application\Port\Outbox\OutboxRelayRepositoryInterface;
use App\Application\Port\Retention\RetentionRepositoryInterface;
use App\Application\Port\Security\PasswordHasherInterface;
use App\Application\Port\Task\TaskRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupRepositoryInterface;
use App\Application\Port\TaskGroup\TaskGroupTaskLinkInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\UseCase\Outbox\Action\OutboxRelayUseCase;
use App\Application\ValueObject\Common\EmailVo;
use App\Shared\Utils\ContainerUtils;
use App\Tests\Support\Trait\TestBed\AssetTestBedTrait;
use App\Tests\Support\Trait\TestBed\FileTestBedTrait;
use App\Tests\Support\Trait\TestBed\OutboxTestBedTrait;
use App\Tests\Support\Trait\TestBed\TaskGroupTestBedTrait;
use App\Tests\Support\Trait\TestBed\TaskTestBedTrait;
use App\Tests\Support\Trait\TestBed\UserTestBedTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Container\ContainerInterface;

final class TestBed
{
    use UserTestBedTrait;
    use TaskTestBedTrait;
    use AssetTestBedTrait;
    use FileTestBedTrait;
    use TaskGroupTestBedTrait;
    use OutboxTestBedTrait;

    public const DEMO_EMAIL = 'demo@example.com';

    public const DEMO_PASSWORD = 'secret123';

    private UserRepositoryInterface $users;

    private AccountRepositoryInterface $accounts;

    private NotificationPreferenceRepositoryInterface $notificationPreferences;

    private RefreshTokenRepositoryInterface $refreshTokens;

    private FileUploadRepositoryInterface $fileUploads;

    private RetentionRepositoryInterface $retention;

    private OutboxRelayRepositoryInterface $outbox;

    private TaskRepositoryInterface $tasks;

    private AssetRepositoryInterface $assets;

    private FileRepositoryInterface $files;

    private TaskGroupRepositoryInterface $taskGroups;

    private AssetTaskLinkInterface $assetTaskLinks;

    private AssetImageLinkInterface $assetImageLinks;

    private TaskGroupTaskLinkInterface $taskGroupTaskLinks;

    private PasswordHasherInterface $passwordHasher;

    private EntityManagerInterface $em;

    private TransactionManagerInterface $transactionManager;

    private function __construct(
        private readonly ContainerInterface $container,
    ) {
        $this->em = ContainerUtils::get($container, EntityManagerInterface::class);
        $this->transactionManager = ContainerUtils::get($container, TransactionManagerInterface::class);
        $this->users = ContainerUtils::get($container, UserRepositoryInterface::class);
        $this->accounts = ContainerUtils::get($container, AccountRepositoryInterface::class);
        $this->notificationPreferences = ContainerUtils::get($container, NotificationPreferenceRepositoryInterface::class);
        $this->refreshTokens = ContainerUtils::get($container, RefreshTokenRepositoryInterface::class);
        $this->fileUploads = ContainerUtils::get($container, FileUploadRepositoryInterface::class);
        $this->retention = ContainerUtils::get($container, RetentionRepositoryInterface::class);
        $this->outbox = ContainerUtils::get($container, OutboxRelayRepositoryInterface::class);
        $this->tasks = ContainerUtils::get($container, TaskRepositoryInterface::class);
        $this->assets = ContainerUtils::get($container, AssetRepositoryInterface::class);
        $this->files = ContainerUtils::get($container, FileRepositoryInterface::class);
        $this->taskGroups = ContainerUtils::get($container, TaskGroupRepositoryInterface::class);
        $this->assetTaskLinks = ContainerUtils::get($container, AssetTaskLinkInterface::class);
        $this->assetImageLinks = ContainerUtils::get($container, AssetImageLinkInterface::class);
        $this->taskGroupTaskLinks = ContainerUtils::get($container, TaskGroupTaskLinkInterface::class);
        $this->passwordHasher = ContainerUtils::get($container, PasswordHasherInterface::class);
    }

    public static function create(ContainerInterface $container): self
    {
        return new self($container);
    }

    public function resetSchema(): void
    {
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();

        if ($metadata === []) {
            return;
        }

        $schemaTool = new SchemaTool($this->em);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    public function clear(): void
    {
        $this->em->clear();
    }

    /**
     * Runs the outbox relay worker once — the same pass the scheduled worker makes.
     */
    public function relayOutbox(): int
    {
        return $this->get(OutboxRelayUseCase::class)->relay();
    }

    /**
     * Runs a write as one unit of work — the same boundary a use case uses.
     * Repositories never flush, so a write outside run() is not persisted.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function run(callable $operation): mixed
    {
        return $this->transactionManager->run($operation);
    }

    public function accountRepository(): AccountRepositoryInterface
    {
        return $this->accounts;
    }

    public function retentionRepository(): RetentionRepositoryInterface
    {
        return $this->retention;
    }

    public function assetTaskLink(): AssetTaskLinkInterface
    {
        return $this->assetTaskLinks;
    }

    public function taskGroupTaskLink(): TaskGroupTaskLinkInterface
    {
        return $this->taskGroupTaskLinks;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    public function get(string $id): object
    {
        return ContainerUtils::get($this->container, $id);
    }

    public function seedDefaultUser(
        ?string $email = null,
        ?string $password = null,
        ?string $fname = null,
        ?string $lname = null,
    ): UserModel {
        $user = $this->createUser(
            email: $email ?? self::DEMO_EMAIL,
            password: $password ?? self::DEMO_PASSWORD,
            fname: $fname ?? 'Demo',
            lname: $lname ?? 'User',
        );
        $this->createOwnedAccount($user);
        $this->clear();

        return $this->users->findById($user->id) ?? $user;
    }

    public function userExistsByEmail(string $email): bool
    {
        return $this->users->existsByEmail(new EmailVo($email));
    }
}
