<?php

declare(strict_types=1);

namespace App\Application\Port\Asset;

/**
 * Association between the Asset aggregate and its image Files (asset_file).
 *
 * Not part of AssetModel: replace() sets the full ordered set of images,
 * keeping link rows (and their position) out of the aggregate persistence.
 */
interface AssetImageLinkInterface
{
    /** @param list<string> $imageFileIds ordered image file ids */
    public function replace(string $assetId, array $imageFileIds): void;
}
