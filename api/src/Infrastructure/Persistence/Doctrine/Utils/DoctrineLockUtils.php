<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Utils;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Row-level locks for PostgreSQL taken inside the current transaction.
 *
 * FOR UPDATE — the row is going to be modified/deleted (DELETE conflicts too).
 * FOR KEY SHARE — the row is only referenced (FK): blocks DELETE and PK updates
 * without blocking ordinary non-key updates.
 *
 * Rows are always locked in ascending id order to keep lock acquisition
 * deterministic across concurrent transactions.
 */
final class DoctrineLockUtils
{
    /** @param list<string> $ids */
    public static function lockForUpdate(
        EntityManagerInterface $entityManager,
        string $table,
        string $idColumn,
        array $ids,
    ): void {
        self::lock($entityManager, $table, $idColumn, $ids, 'FOR UPDATE');
    }

    /** @param list<string> $ids */
    public static function lockForKeyShare(
        EntityManagerInterface $entityManager,
        string $table,
        string $idColumn,
        array $ids,
    ): void {
        self::lock($entityManager, $table, $idColumn, $ids, 'FOR KEY SHARE');
    }

    /** @param list<string> $ids */
    private static function lock(
        EntityManagerInterface $entityManager,
        string $table,
        string $idColumn,
        array $ids,
        string $clause,
    ): void {
        if ($ids === []) {
            return;
        }

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        $connection = $entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        [$placeholders, $params, $types] = DoctrineUuidUtils::expandInList($ids, $platform, 'lockId');

        $sql = strtr(
            'SELECT {id} FROM {table} WHERE {id} IN ({placeholders}) ORDER BY {id} {clause}',
            [
                '{id}' => $idColumn,
                '{table}' => $table,
                '{placeholders}' => implode(', ', $placeholders),
                '{clause}' => $clause,
            ],
        );

        $connection->fetchFirstColumn($sql, $params, $types);
    }
}
