<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\SoftDelete;

use DateTimeImmutable;

/**
 * Marks a Doctrine entity as soft-deletable: the row stays in the table,
 * `deletedAt` records when it was logically deleted.
 */
interface SoftDeletableInterface
{
    public function isDeleted(): bool;

    public function getDeletedAt(): ?DateTimeImmutable;

    public function markDeleted(DateTimeImmutable $deletedAt): void;
}
