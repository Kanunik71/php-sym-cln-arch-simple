<?php

declare(strict_types=1);

namespace App\Application\Utils\Collection;

use App\Application\Model\Common\IdentifiableInterface;
use App\Shared\Utils\ArrayUtils;

final class CollectionUtils
{
    /**
     * @param array<IdentifiableInterface> $entities
     *
     * @return list<string>
     */
    public static function ids(array $entities): array
    {
        return ArrayUtils::valuesMap(
            $entities,
            static fn (IdentifiableInterface $entity): string => $entity->getId(),
        );
    }

    /**
     * @template T of IdentifiableInterface
     *
     * @param list<T> $entities
     *
     * @return array<string, T>
     */
    public static function keyById(array $entities): array
    {
        return ArrayUtils::keyBy(
            $entities,
            static fn (IdentifiableInterface $entity): string => $entity->getId(),
        );
    }
}
