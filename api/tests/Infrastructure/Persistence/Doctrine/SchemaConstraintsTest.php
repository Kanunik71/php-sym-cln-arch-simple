<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\IntValueTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\AssociationMapping;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Doctrine\ORM\Mapping\ToOneOwningSideMapping;

final class SchemaConstraintsTest extends DatabaseTestCase
{
    use IntValueTrait;

    public function testGeneratedSchemaHasNoForeignKeysAndMetadataHasNoDeleteCascades(): void
    {
        $entityManager = $this->bed->get(EntityManagerInterface::class);
        $foreignKeyCount = $entityManager->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM pg_constraint WHERE contype = 'f'",
        );
        self::assertSame(0, self::intValue($foreignKeyCount));

        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        self::assertNotEmpty($metadata);

        foreach ($metadata as $classMetadata) {
            foreach ($classMetadata->getAssociationNames() as $field) {
                $mapping = $classMetadata->getAssociationMapping($field);
                self::assertInstanceOf(AssociationMapping::class, $mapping);
                self::assertFalse(
                    $mapping->isCascadeRemove(),
                    sprintf('%s::$%s must not use cascade remove.', $classMetadata->getName(), $field),
                );
                self::assertFalse(
                    $mapping->orphanRemoval,
                    sprintf('%s::$%s must not use orphanRemoval.', $classMetadata->getName(), $field),
                );

                $joinColumns = [];

                if ($mapping instanceof ToOneOwningSideMapping) {
                    $joinColumns = $mapping->joinColumns;
                }

                if ($mapping instanceof ManyToManyOwningSideMapping) {
                    $joinColumns = [
                        ...$mapping->joinTable->joinColumns,
                        ...$mapping->joinTable->inverseJoinColumns,
                    ];
                }

                foreach ($joinColumns as $joinColumn) {
                    self::assertNull(
                        $joinColumn->onDelete,
                        sprintf('%s::$%s must not declare onDelete.', $classMetadata->getName(), $field),
                    );
                }
            }
        }
    }
}
