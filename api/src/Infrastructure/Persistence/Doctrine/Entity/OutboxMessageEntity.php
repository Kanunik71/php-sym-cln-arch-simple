<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Entity;

use App\Application\Enum\Outbox\OutboxKindEnum;
use App\Shared\Utils\UidUtils;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
#[ORM\Index(name: 'IDX_OUTBOX_PENDING', columns: [self::COLUMN_PROCESSED_AT, self::COLUMN_AVAILABLE_AT])]
class OutboxMessageEntity
{
    public const TABLE = 'outbox_messages';

    public const COLUMN_ID = 'id';
    public const COLUMN_KIND = 'kind';
    public const COLUMN_PAYLOAD = 'payload';
    public const COLUMN_CREATED_AT = 'created_at';
    public const COLUMN_AVAILABLE_AT = 'available_at';
    public const COLUMN_PROCESSED_AT = 'processed_at';
    public const COLUMN_ATTEMPTS = 'attempts';
    public const COLUMN_LAST_ERROR = 'last_error';

    /** Doctrine property names for DQL (not SQL column names). */
    public const FIELD_ID = 'id';
    public const FIELD_KIND = 'kind';
    public const FIELD_PAYLOAD = 'payload';
    public const FIELD_CREATED_AT = 'createdAt';
    public const FIELD_AVAILABLE_AT = 'availableAt';
    public const FIELD_PROCESSED_AT = 'processedAt';
    public const FIELD_ATTEMPTS = 'attempts';
    public const FIELD_LAST_ERROR = 'lastError';

    #[ORM\Id]
    #[ORM\Column(name: self::COLUMN_ID, type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(name: self::COLUMN_KIND, type: 'string', enumType: OutboxKindEnum::class, length: 50)]
    private OutboxKindEnum $kind = OutboxKindEnum::DispatchMessage;

    #[ORM\Column(name: self::COLUMN_PAYLOAD, type: 'text')]
    private string $payload = '';

    #[ORM\Column(name: self::COLUMN_CREATED_AT)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: self::COLUMN_AVAILABLE_AT)]
    private DateTimeImmutable $availableAt;

    #[ORM\Column(name: self::COLUMN_PROCESSED_AT, nullable: true)]
    private ?DateTimeImmutable $processedAt = null;

    #[ORM\Column(name: self::COLUMN_ATTEMPTS)]
    private int $attempts = 0;

    #[ORM\Column(name: self::COLUMN_LAST_ERROR, type: 'text', nullable: true)]
    private ?string $lastError = null;

    public function __construct()
    {
        $this->id = UidUtils::generate();
        $this->createdAt = new DateTimeImmutable();
        $this->availableAt = $this->createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getKind(): OutboxKindEnum
    {
        return $this->kind;
    }

    public function setKind(OutboxKindEnum $kind): self
    {
        $this->kind = $kind;

        return $this;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function setPayload(string $payload): self
    {
        $this->payload = $payload;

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

    public function getAvailableAt(): DateTimeImmutable
    {
        return $this->availableAt;
    }

    public function setAvailableAt(DateTimeImmutable $availableAt): self
    {
        $this->availableAt = $availableAt;

        return $this;
    }

    public function getProcessedAt(): ?DateTimeImmutable
    {
        return $this->processedAt;
    }

    public function setProcessedAt(?DateTimeImmutable $processedAt): self
    {
        $this->processedAt = $processedAt;

        return $this;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function setAttempts(int $attempts): self
    {
        $this->attempts = $attempts;

        return $this;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function setLastError(?string $lastError): self
    {
        $this->lastError = $lastError;

        return $this;
    }
}
