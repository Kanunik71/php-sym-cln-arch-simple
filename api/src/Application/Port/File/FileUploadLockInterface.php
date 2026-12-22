<?php

declare(strict_types=1);

namespace App\Application\Port\File;

use App\Application\Model\File\FileUploadModel;

/**
 * Pessimistic row locks on the file_uploads table inside the current transaction.
 *
 * Only UseCase may depend on this port: Services receive already locked models.
 */
interface FileUploadLockInterface
{
    /**
     * Pessimistic row lock FOR UPDATE inside the current transaction.
     *
     * @param list<string> $ids
     *
     * @return array<string, FileUploadModel> map keyed by upload id
     */
    public function lockForUpdateByIds(array $ids): array;
}
