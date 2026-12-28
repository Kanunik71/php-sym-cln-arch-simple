<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use stdClass;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
#[ORM\UniqueConstraint(name: self::UNIQ_USER_ACCOUNT, columns: [self::COLUMN_USER_ID, self::COLUMN_ACCOUNT_ID])]
#[ORM\Index(name: 'IDX_USER_NOTIFICATION_PREFERENCES_ACCOUNT', columns: [self::COLUMN_ACCOUNT_ID, self::COLUMN_ID])]
class UserNotificationPreferencesEntity
{
    /** Doctrine property names for DQL (not SQL column names). */
    public const FIELD_ID = 'id';
    public const FIELD_USER = 'user';
    public const FIELD_USER_ID = 'userId';
    public const FIELD_ACCOUNT_ID = 'accountId';
    public const FIELD_PREFERENCES = 'preferences';
    public const FIELD_CREATED_AT = 'createdAt';
    public const FIELD_UPDATED_AT = 'updatedAt';

    public const TABLE = 'user_notification_preferences';
    public const UNIQ_USER_ACCOUNT = 'UNIQ_USER_NOTIFICATION_PREFERENCES_USER_ACCOUNT';
    public const COLUMN_ID = 'id';
    public const COLUMN_USER_ID = 'user_id';
    public const COLUMN_ACCOUNT_ID = 'account_id';
    public const COLUMN_PREFERENCES = 'preferences';
    public const COLUMN_CREATED_AT = 'created_at';
    public const COLUMN_UPDATED_AT = 'updated_at';

    #[ORM\Id]
    #[ORM\Column(name: self::COLUMN_ID, type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: self::COLUMN_USER_ID, referencedColumnName: UserEntity::COLUMN_ID, nullable: false)]
    private UserEntity $user;

    /** Read-only mirror of user_id — hydrates without joining users. */
    #[ORM\Column(name: self::COLUMN_USER_ID, type: 'uuid', insertable: false, updatable: false)]
    private Uuid $userId;

    #[ORM\Column(name: self::COLUMN_ACCOUNT_ID, type: 'uuid')]
    private Uuid $accountId;

    /**
     * Empty map is stored as a JSON object `{}` (stdClass); Doctrine decodes
     * both `{}` and `[]` to an empty PHP array. The raw decoded value is kept
     * mixed so malformed non-object JSONB hydrates the entity and is rejected
     * by the mapper instead of failing property assignment.
     */
    #[ORM\Column(name: self::COLUMN_PREFERENCES, type: 'jsonb')]
    private mixed $preferences = [];

    #[ORM\Column(name: self::COLUMN_CREATED_AT)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: self::COLUMN_UPDATED_AT)]
    private DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->id = UidUtils::generate();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function setId(Uuid $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function setUser(UserEntity $user): self
    {
        $this->user = $user;
        $this->userId = $user->getId();

        return $this;
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function getAccountId(): Uuid
    {
        return $this->accountId;
    }

    public function setAccountId(Uuid $accountId): self
    {
        $this->accountId = $accountId;

        return $this;
    }

    public function getPreferences(): mixed
    {
        return $this->preferences instanceof stdClass ? [] : $this->preferences;
    }

    /** @param array<array-key, mixed> $preferences */
    public function setPreferences(array $preferences): self
    {
        $this->preferences = $preferences === [] ? new stdClass() : $preferences;

        return $this;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(DateTimeImmutable $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }
}
