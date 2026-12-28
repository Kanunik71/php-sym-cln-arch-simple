<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use App\Application\ValueObject\Account\AccountNameVo;
use App\Infrastructure\Persistence\Doctrine\SoftDelete\SoftDeletableInterface;
use App\Infrastructure\Persistence\Doctrine\SoftDelete\SoftDeletableTrait;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
#[ORM\Index(name: 'IDX_ACCOUNTS_OWNER_ID', columns: [self::COLUMN_OWNER_ID])]
#[ORM\Index(name: 'IDX_ACCOUNTS_DELETED_AT', columns: [self::COLUMN_DELETED_AT], options: ['where' => '('.self::COLUMN_DELETED_AT.' IS NOT NULL)'])]
class AccountEntity implements SoftDeletableInterface
{
    use SoftDeletableTrait;

    public const TABLE = 'accounts';

    public const FIELD_ID = 'id';
    public const FIELD_NAME = 'name';
    public const FIELD_OWNER_ID = 'ownerId';
    public const FIELD_CREATED_AT = 'createdAt';
    public const FIELD_UPDATED_AT = 'updatedAt';
    public const FIELD_DELETED_AT = 'deletedAt';

    public const COLUMN_ID = 'id';
    public const COLUMN_NAME = 'name';
    public const COLUMN_OWNER_ID = 'owner_id';
    public const COLUMN_CREATED_AT = 'created_at';
    public const COLUMN_UPDATED_AT = 'updated_at';
    public const COLUMN_DELETED_AT = 'deleted_at';

    #[ORM\Id]
    #[ORM\Column(name: self::COLUMN_ID, type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(name: self::COLUMN_NAME, length: AccountNameVo::MAX_LENGTH)]
    private string $name = '';

    #[ORM\Column(name: self::COLUMN_OWNER_ID, type: 'uuid')]
    private Uuid $ownerId;

    #[ORM\Column(name: self::COLUMN_CREATED_AT)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: self::COLUMN_UPDATED_AT)]
    private DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->id = UidUtils::generate();
        $now = new DateTimeImmutable();
        $this->createdAt = $now;
        $this->updatedAt = $now;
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

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getOwnerId(): Uuid
    {
        return $this->ownerId;
    }

    public function setOwnerId(Uuid $ownerId): self
    {
        $this->ownerId = $ownerId;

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
