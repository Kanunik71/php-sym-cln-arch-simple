<?php

declare(strict_types=1);

namespace App\Tests\Application\Utils\Collection;

use App\Application\Model\Common\IdentifiableInterface;
use App\Application\Utils\Collection\ArrayUtils;
use PHPUnit\Framework\TestCase;

final class ArrayUtilsTest extends TestCase
{
    public function testIdsExtractsIdsInOrder(): void
    {
        $entities = [
            $this->identifiable('a'),
            $this->identifiable('b'),
            $this->identifiable('c'),
        ];

        $this->assertSame(['a', 'b', 'c'], ArrayUtils::ids($entities));
    }

    public function testIdsReturnsEmptyListForEmptyInput(): void
    {
        $this->assertSame([], ArrayUtils::ids([]));
    }

    public function testValuesMapMapsAndReindexes(): void
    {
        $items = [2 => 'a', 5 => 'b'];

        $this->assertSame(
            ['A', 'B'],
            ArrayUtils::valuesMap($items, static fn (string $item): string => strtoupper($item)),
        );
    }

    public function testKeyByIndexesItemsByKey(): void
    {
        $this->assertSame(
            ['a' => 1, 'b' => 2],
            ArrayUtils::keyBy([1, 2], static fn (int $item): string => $item === 1 ? 'a' : 'b'),
        );
    }

    public function testKeyByKeepsLastValueForDuplicateKey(): void
    {
        $first = $this->identifiable('dup');
        $second = $this->identifiable('dup');

        $this->assertSame(
            ['dup' => $second],
            ArrayUtils::keyBy([$first, $second], static fn (IdentifiableInterface $item): string => $item->getId()),
        );
    }

    public function testKeyByReturnsEmptyArrayForEmptyInput(): void
    {
        $this->assertSame([], ArrayUtils::keyBy([], static fn (mixed $item): string => (string) $item));
    }

    public function testKeyByIdIndexesEntitiesById(): void
    {
        $first = $this->identifiable('a');
        $second = $this->identifiable('b');

        $this->assertSame(
            ['a' => $first, 'b' => $second],
            ArrayUtils::keyById([$first, $second]),
        );
    }

    public function testKeyByIdReturnsEmptyArrayForEmptyInput(): void
    {
        $this->assertSame([], ArrayUtils::keyById([]));
    }

    public function testValuesMapReturnsEmptyListForEmptyInput(): void
    {
        $this->assertSame([], ArrayUtils::valuesMap([], static fn (mixed $item): mixed => $item));
    }

    public function testUniquePreservingOrderDropsDuplicatesKeepingFirstOrder(): void
    {
        $this->assertSame(['b', 'a', 'c'], ArrayUtils::uniquePreservingOrder(['b', 'a', 'b', 'c', 'a']));
    }

    public function testUniqueSortedRemovesDuplicatesAndSorts(): void
    {
        $this->assertSame(['a', 'b', 'c'], ArrayUtils::uniqueSorted(['c', 'a', 'b', 'a']));
    }

    public function testUniqueSortedReturnsEmptyListForEmptyInput(): void
    {
        $this->assertSame([], ArrayUtils::uniqueSorted([]));
    }

    private function identifiable(string $id): IdentifiableInterface
    {
        return new class($id) implements IdentifiableInterface {
            public function __construct(private readonly string $id)
            {
            }

            public function getId(): string
            {
                return $this->id;
            }
        };
    }
}
