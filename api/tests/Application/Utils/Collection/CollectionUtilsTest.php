<?php

declare(strict_types=1);

namespace App\Tests\Application\Utils\Collection;

use App\Application\Model\Common\IdentifiableInterface;
use App\Application\Utils\Collection\CollectionUtils;
use PHPUnit\Framework\TestCase;

final class CollectionUtilsTest extends TestCase
{
    public function testIdsExtractsIdsInOrder(): void
    {
        $entities = [
            $this->identifiable('a'),
            $this->identifiable('b'),
            $this->identifiable('c'),
        ];

        $this->assertSame(['a', 'b', 'c'], CollectionUtils::ids($entities));
    }

    public function testIdsReturnsEmptyListForEmptyInput(): void
    {
        $this->assertSame([], CollectionUtils::ids([]));
    }

    public function testKeyByIdIndexesEntitiesById(): void
    {
        $first = $this->identifiable('a');
        $second = $this->identifiable('b');

        $this->assertSame(
            ['a' => $first, 'b' => $second],
            CollectionUtils::keyById([$first, $second]),
        );
    }

    public function testKeyByIdReturnsEmptyArrayForEmptyInput(): void
    {
        $this->assertSame([], CollectionUtils::keyById([]));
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
