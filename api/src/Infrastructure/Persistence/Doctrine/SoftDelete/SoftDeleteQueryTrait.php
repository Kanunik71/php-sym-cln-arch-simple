<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\SoftDelete;

use Doctrine\ORM\QueryBuilder;

trait SoftDeleteQueryTrait
{
    /**
     * Excludes soft-deleted rows from the query. Callers that need to see
     * deleted rows (maintenance jobs) build their own query instead.
     */
    protected function applyNotDeleted(QueryBuilder $qb, string $alias, string $field): QueryBuilder
    {
        return $qb->andWhere($alias.'.'.$field.' IS NULL');
    }
}
