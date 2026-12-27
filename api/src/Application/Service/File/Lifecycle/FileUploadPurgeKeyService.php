<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Model\File\FileModel;
use App\Application\Model\File\FileUploadCleanupItemModel;

final readonly class FileUploadPurgeKeyService
{
    /**
     * Storage keys to purge for deleted upload sessions: incomplete sessions
     * own both the staging object and the final object key; Completed sessions
     * only lose their row (the file row is handled separately).
     *
     * @param list<FileUploadCleanupItemModel> $items
     *
     * @return list<string>
     */
    public function storageKeysFor(array $items): array
    {
        $storageKeys = [];

        foreach ($items as $item) {
            if ($item->status === FileUploadStatusEnum::Completed) {
                continue;
            }

            $storageKeys[] = $item->stagingKey;
            $storageKeys[] = FileModel::storageKey($item->id);
        }

        return $storageKeys;
    }
}
