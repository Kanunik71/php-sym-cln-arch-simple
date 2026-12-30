<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\Tool;

use Doctrine\Bundle\DoctrineBundle\Middleware\BacktraceDebugDataHolder;
use PHPUnit\Framework\Assert;

/**
 * Captures SQL statements executed on the default connection through the
 * DoctrineBundle debug middleware (test/debug environment) and asserts their
 * relative order.
 */
trait SqlQueryCaptureTrait
{
    /**
     * @param callable(): mixed $action
     *
     * @return list<string>
     */
    protected function captureSql(callable $action): array
    {
        $holder = $this->debugDataHolder();
        $holder->reset();

        $action();

        $data = $holder->getData();
        $queries = $data['default'] ?? [];
        $statements = [];

        foreach ($queries as $query) {
            $sql = $query['sql'] ?? null;
            if (is_string($sql)) {
                $statements[] = $sql;
            }
        }

        return $statements;
    }

    /**
     * Asserts that statements containing the given fragments appear in the
     * list in the same order (each next fragment is searched after the previous).
     *
     * @param list<string> $statements
     * @param list<string> $needles
     */
    protected function assertSqlOrder(array $statements, array $needles): void
    {
        $previous = -1;

        foreach ($needles as $needle) {
            $found = null;

            foreach ($statements as $index => $sql) {
                if ($index > $previous && str_contains($sql, $needle)) {
                    $found = $index;
                    break;
                }
            }

            Assert::assertNotNull(
                $found,
                sprintf('SQL fragment "%s" not found after index %d in: %s', $needle, $previous, implode(' | ', $statements)),
            );
            $previous = $found;
        }
    }

    private function debugDataHolder(): BacktraceDebugDataHolder
    {
        $holder = static::getContainer()->get('doctrine.debug_data_holder');
        Assert::assertInstanceOf(BacktraceDebugDataHolder::class, $holder);

        return $holder;
    }
}
