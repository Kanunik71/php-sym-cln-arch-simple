<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Schema;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/**
 * The database schema intentionally has no foreign keys: referential integrity
 * is maintained by the Application and by the orphan reconciliation job.
 * Doctrine still maps associations for DQL joins/hydration, so the generated
 * schema must be stripped of FKs for SchemaTool, migrations:diff and validation.
 */
final readonly class NoForeignKeySchemaSubscriber
{
    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        $schema = $args->getSchema();

        foreach ($schema->getTables() as $table) {
            foreach ($table->getForeignKeys() as $foreignKey) {
                $table->dropForeignKey($foreignKey->getName());
            }
        }
    }
}
