<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Relations;

use Closure;

/**
 * Typed parent-to-list bucket: queues parent ids per scope, loads missing ones
 * in one batch, caches misses and returns lists by parent id.
 *
 * @template T
 */
final class ListRelationMap
{
    /** @var array<string, array<string, list<T>>> scope => parentId => items */
    private array $map = [];

    /** @var array<string, array<string, true>> scope => parentId => true */
    private array $pending = [];

    /** @var array<string, array<string, true>> scope => parentId => true */
    private array $requested = [];

    /**
     * @param Closure(list<string>, string): array<string, list<T>> $load
     */
    public function __construct(
        private readonly Closure $load,
    ) {
    }

    public function addId(?string $id, string $scope = ''): void
    {
        if ($id === null || $id === '' || $this->isKnown($id, $scope)) {
            return;
        }

        $this->pending[$scope][$id] = true;
    }

    /**
     * @param list<string> $ids
     */
    public function addIds(array $ids, string $scope = ''): void
    {
        foreach ($ids as $id) {
            $this->addId($id, $scope);
        }
    }

    public function load(): void
    {
        foreach ($this->pending as $scope => $ids) {
            $missing = [];

            foreach ($ids as $id => $_) {
                if (isset($this->requested[$scope][$id])) {
                    continue;
                }

                $this->requested[$scope][$id] = true;
                $missing[] = $id;
            }

            if ($missing === []) {
                continue;
            }

            foreach (($this->load)($missing, $scope) as $parentId => $items) {
                $this->map[$scope][$parentId] = $items;
            }
        }

        $this->pending = [];
    }

    /**
     * @return list<T>
     */
    public function get(string $id, string $scope = ''): array
    {
        return $this->map[$scope][$id] ?? [];
    }

    /**
     * @return array<string, list<T>> loaded entries including empty lists returned by the loader
     */
    public function all(string $scope = ''): array
    {
        return $this->map[$scope] ?? [];
    }

    private function isKnown(string $id, string $scope): bool
    {
        return isset($this->map[$scope][$id])
            || isset($this->pending[$scope][$id])
            || isset($this->requested[$scope][$id]);
    }
}
