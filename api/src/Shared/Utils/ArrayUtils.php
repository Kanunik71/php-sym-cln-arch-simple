<?php

declare(strict_types=1);

namespace App\Shared\Utils;

final class ArrayUtils
{
    /**
     * @template TIn
     * @template TOut
     *
     * @param array<TIn>          $items
     * @param callable(TIn): TOut $mapper
     *
     * @return list<TOut>
     */
    public static function valuesMap(array $items, callable $mapper): array
    {
        return array_values(array_map($mapper, $items));
    }

    /**
     * @template T
     * @template TKey of array-key
     *
     * @param array<T>          $items
     * @param callable(T): TKey $keyOf
     *
     * @return array<TKey, T>
     */
    public static function keyBy(array $items, callable $keyOf): array
    {
        $keyed = [];

        foreach ($items as $item) {
            $keyed[$keyOf($item)] = $item;
        }

        return $keyed;
    }

    /**
     * Drops duplicates silently, keeping the order of the first occurrence.
     *
     * @param list<string> $items
     *
     * @return list<string>
     */
    public static function uniquePreservingOrder(array $items): array
    {
        return array_values(array_unique($items));
    }

    /**
     * Canonical list: no duplicates, in a deterministic order.
     *
     * The same set of values yields the same list regardless of the source order.
     *
     * @param list<string> $items
     *
     * @return list<string>
     */
    public static function uniqueSorted(array $items): array
    {
        $unique = self::uniquePreservingOrder($items);
        sort($unique, SORT_STRING);

        return $unique;
    }
}
