<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\Common;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

trait DatabaseRawSqlTrait
{
    use IntValueTrait;

    protected function rawConnection(): Connection
    {
        return $this->bed->get(EntityManagerInterface::class)->getConnection();
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function rawExec(string $sql, array $params = []): void
    {
        $this->rawConnection()->executeStatement($sql, $params);
    }

    /**
     * @param array<string, mixed> $params
     */
    protected function rawCount(string $sql, array $params = []): int
    {
        return self::intValue($this->rawConnection()->fetchOne($sql, $params));
    }
}
