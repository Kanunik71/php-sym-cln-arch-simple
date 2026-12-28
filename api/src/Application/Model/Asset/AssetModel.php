<?php

declare(strict_types=1);

namespace App\Application\Model\Asset;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Model\Common\IdentifiableInterface;
use App\Application\Utils\Wire\StringAssertUtils;
use App\Application\ValueObject\Common\MoneyVo;
use DateTimeImmutable;

/**
 * Persistence model - mirrors assets table columns.
 */
final readonly class AssetModel implements IdentifiableInterface
{
    /** Persisted column max length (assets.name). */
    public const NAME_MAX_LENGTH = 255;

    public string $name;
    public MoneyVo $price;

    public function __construct(
        public string $id,
        public string $accountId,
        string $name,
        MoneyVo $price,
        public AssetTypeEnum $type,
        public string $ownerId,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
        $this->name = StringAssertUtils::notBlankMaxLength($name, self::NAME_MAX_LENGTH, 'Asset name');
        $this->price = $price;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function withNameAndPrice(string $name, MoneyVo $price): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            name: $name,
            price: $price,
            type: $this->type,
            ownerId: $this->ownerId,
            createdAt: $this->createdAt,
            updatedAt: new DateTimeImmutable(),
        );
    }
}
