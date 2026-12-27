<?php

declare(strict_types=1);

namespace App\Application\Model\Integrity\Read;

final readonly class OrphanCleanupResultModel
{
    public function __construct(
        public int $repaired,
    ) {
    }
}
