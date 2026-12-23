<?php

declare(strict_types=1);

namespace App\Application\Policy\File;

use App\Application\Model\File\FileModel;

final readonly class AttachFilePolicy
{
    // Temporary (first attach) and Permanent (re-attach / already linked) are both allowed.
    public function canAttach(FileModel $file, string $userId): bool
    {
        return $file->ownerId === $userId;
    }
}
