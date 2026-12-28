<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
#[ORM\UniqueConstraint(name: self::UNIQ_ACCOUNT_USER, columns: [self::COLUMN_ACCOUNT_ID, self::COLUMN_USER_ID])]
#[ORM\Index(name: 'IDX_ACCOUNT_USERS_USER_ID', columns: [self::COLUMN_USER_ID])]
#[ORM\Index(name: 'IDX_ACCOUNT_USERS_ACCOUNT_ID', columns: [self::COLUMN_ACCOUNT_ID])]
class AccountUserEntity
{
    public const TABLE = 'account_users';
    public const UNIQ_ACCOUNT_USER = 'UNIQ_ACCOUNT_USER';

    public const FIELD_ID = 'id';
    public const FIELD_ACCOUNT_ID = 'accountId';
    public const FIELD_USER_ID = 'userId';
    public const FIELD_ROLE = 'role';
    public const FIELD_CREATED_AT = 'createdAt';

    public const COLUMN_ID = 'id';
    public const COLUMN_ACCOUNT_ID = 'account_id';
    public const COLUMN_USER_ID = 'user_id';
    public const COLUMN_ROLE = 'role';
    public const COLUMN_CREATED_AT = 'created_at';

    #[ORM\Id]
    #[ORM\Column(name: self::COLUMN_ID, type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(name: self::COLUMN_ACCOUNT_ID, type: 'uuid')]
    private Uuid $accountId;

    #[ORM\Column(name: self::COLUMN_USER_ID, type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(name: self::COLUMN_ROLE, length: 16, type: 'string', enumType: AccountRoleEnum::class)]
    private AccountRoleEnum $role = AccountRoleEnum::Member;

    #[ORM\Column(name: self::COLUMN_CREATED_AT)]
    private DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->id = UidUtils::generate();
        $this->createdAt = new DateTimeImmutable();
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

    public function getAccountId(): Uuid
    {
        return $this->accountId;
    }

    public function setAccountId(Uuid $accountId): self
    {
        $this->accountId = $accountId;

        return $this;
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function setUserId(Uuid $userId): self
    {
        $this->userId = $userId;

        return $this;
    }

    public function getRole(): AccountRoleEnum
    {
        return $this->role;
    }

    public function setRole(AccountRoleEnum $role): self
    {
        $this->role = $role;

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
}
