<?php

declare(strict_types=1);

namespace App\Application\Model\Asset\Action;

use App\Application\Exception\ValidationException;
use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Model\Common\HasFilesInterface;
use App\Application\Utils\Collection\ArrayUtils;
use App\Application\Utils\Wire\InputAssertUtils;
use App\Application\ValueObject\Common\MoneyVo;

final readonly class AssetUpdateModel implements ArrayableModelInterface, HasFilesInterface
{
    public const MAX_IMAGE_FILE_IDS = 50;

    /** @var list<string> */
    public array $imageFileIds;

    /**
     * @param list<string> $imageFileIds
     */
    public function __construct(
        public string $name,
        public MoneyVo $price,
        array $imageFileIds = [],
    ) {
        $this->imageFileIds = ArrayUtils::uniquePreservingOrder($imageFileIds);

        if (count($this->imageFileIds) > self::MAX_IMAGE_FILE_IDS) {
            throw new ValidationException(sprintf('Field "imageFileIds" must not contain more than %d items.', self::MAX_IMAGE_FILE_IDS));
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            name: InputAssertUtils::requiredString($data['name'] ?? null, 'name'),
            price: new MoneyVo(InputAssertUtils::requiredFloat($data['price'] ?? null, 'price')),
            imageFileIds: InputAssertUtils::optionalUuidList($data['imageFileIds'] ?? null, 'imageFileIds') ?? [],
        );
    }

    /** @return list<string> */
    public function getFileIds(): array
    {
        return $this->imageFileIds;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'price' => $this->price->toFloat(),
            'imageFileIds' => $this->imageFileIds,
        ];
    }
}
