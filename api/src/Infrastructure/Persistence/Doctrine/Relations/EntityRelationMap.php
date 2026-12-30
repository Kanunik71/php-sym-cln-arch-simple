<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Relations;

use Closure;

/**
 * Typed entity bucket: queues ids per scope, loads missing ones in one batch,
 * caches misses and reuses loaded entities across calls.
 *
 * @template T of object
 */
final class EntityRelationMap
{
    /** @var array<string, array<string, T>> scope => id => entity */
    private array $map = [];

    /** @var array<string, array<string, true>> scope => id => true */
    private array $pending = [];

    /** @var array<string, array<string, true>> scope => id => true */
    private array $requested = [];

    /**
     * @param Closure(list<string>, string): list<T> $load
     * @param Closure(T): string                     $idOf
     */
    public function __construct(
        private readonly Closure $load,
        private readonly Closure $idOf,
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

            foreach (($this->load)($missing, $scope) as $entity) {
                $this->map[$scope][($this->idOf)($entity)] = $entity;
            }
        }

        $this->pending = [];
    }

    /**
     * @return T|null
     */
    public function getById(string $id, string $scope = ''): ?object
    {
        return $this->map[$scope][$id] ?? null;
    }

    private function isKnown(string $id, string $scope): bool
    {
        return isset($this->map[$scope][$id])
            || isset($this->pending[$scope][$id])
            || isset($this->requested[$scope][$id]);
    }
}
