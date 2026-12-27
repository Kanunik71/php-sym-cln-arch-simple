<?php

declare(strict_types=1);

namespace App\Application\Port\User;

/**
 * Explicit link cleanup between users and files: clears users.avatar_file_id
 * before the referenced files are deleted (there is no DB foreign key).
 */
interface UserAvatarLinkInterface
{
    /**
     * @param list<string> $fileIds
     */
    public function clearByFileIds(array $fileIds): void;
}
