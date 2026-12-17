<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Reference;

/**
 * Checks whether a files row is still referenced by one aggregate family.
 *
 * Every table/column that references `files` owns a provider; adding a new
 * referencing aggregate means adding a provider (tagged
 * `app.file_reference_provider`), not editing a shared SQL query.
 */
interface FileReferenceProviderInterface
{
    public function isReferenced(string $fileId): bool;
}
