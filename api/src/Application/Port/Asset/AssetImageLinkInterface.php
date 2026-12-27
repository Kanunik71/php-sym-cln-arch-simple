<?php

declare(strict_types=1);

namespace App\Application\Port\Asset;

/**
 * Association between the Asset aggregate and its image Files (asset_file).
 *
 * Not part of AssetModel: replace() sets the full ordered set of image links
 * (the array index is the position). The stored set is read through this port
 * as well: listImageFileIds() for one asset.
 */
interface AssetImageLinkInterface
{
    /**
     * Stored image file ids ordered by position (first = main image).
     *
     * @return list<string>
     */
    public function listImageFileIds(string $assetId): array;

    /**
     * Deletes image links of the given assets and returns the unique file ids
     * that were detached.
     *
     * @param list<string> $assetIds
     *
     * @return list<string>
     */
    public function deleteByAssetIdsReturningFileIds(array $assetIds): array;

    /**
     * Deletes one batch of image links whose asset or file row is missing.
     * Returns file_id per deleted link row with duplicates preserved.
     *
     * @return list<string>
     */
    public function deleteOrphanedBatch(int $limit): array;

    /** @param list<string> $imageFileIds ordered image file ids */
    public function replace(string $assetId, array $imageFileIds): void;
}
