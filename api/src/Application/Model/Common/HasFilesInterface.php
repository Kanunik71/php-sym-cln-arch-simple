<?php

declare(strict_types=1);

namespace App\Application\Model\Common;

/**
 * A model that declares file ids it owns (single file columns, id lists, etc.):
 * the implementation returns the full list of non-null file ids of all its file fields.
 */
interface HasFilesInterface
{
    /** @return list<string> */
    public function getFileIds(): array;
}
