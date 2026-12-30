<?php

declare(strict_types=1);

namespace App\Application\Port\File;

/**
 * Association between an aggregate and its file links (for example asset_file).
 *
 * The link adapter owns the file id diff: replaceFiles() and deleteByEntityIds()
 * return the file ids whose links were removed so FileAssignmentService can
 * queue FileDetachedEvent for them. Callers must go through
 * FileAssignmentService::apply() / applyDelete() instead of calling these
 * mutators directly.
 */
interface FileLinkInterface
{
    /**
     * Replaces the full ordered set of file links of the entity (the array
     * index is the position when the link has positions) and returns the file
     * ids whose links were removed.
     *
     * @param list<string> $fileIds
     *
     * @return list<string>
     */
    public function replaceFiles(string $entityId, array $fileIds): array;

    /**
     * Deletes all file links of the given entities and returns the file ids
     * that were detached.
     *
     * @param list<string> $entityIds
     *
     * @return list<string>
     */
    public function deleteByEntityIds(array $entityIds): array;
}
