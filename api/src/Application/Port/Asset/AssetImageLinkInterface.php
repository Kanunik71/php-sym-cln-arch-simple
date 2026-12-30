<?php

declare(strict_types=1);

namespace App\Application\Port\Asset;

use App\Application\Port\File\FileLinkInterface;

/**
 * Association between the Asset aggregate and its image Files (asset_file).
 *
 * Not part of AssetModel: replaceFiles() sets the full ordered set of image
 * links (the array index is the position) and returns the file ids detached by
 * this replacement; deleteByEntityIds() removes every image link of the assets
 * and returns the detached file ids. The stored set is read through this port
 * as well: listImageFileIds() for one asset.
 */
interface AssetImageLinkInterface extends FileLinkInterface
{
    /**
     * Stored image file ids ordered by position (first = main image).
     *
     * @return list<string>
     */
    public function listImageFileIds(string $assetId): array;

    /**
     * Deletes one batch of image links whose asset or file row is missing.
     * Returns file_id per deleted link row with duplicates preserved.
     *
     * @return list<string>
     */
    public function deleteOrphanedBatch(int $limit): array;

    /**
     * Sets the full ordered set of image links and returns the file ids whose
     * links were removed.
     *
     * @param list<string> $imageFileIds ordered image file ids
     *
     * @return list<string>
     */
    public function replaceFiles(string $assetId, array $imageFileIds): array;
}
