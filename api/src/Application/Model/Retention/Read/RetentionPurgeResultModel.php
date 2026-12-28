<?php

declare(strict_types=1);

namespace App\Application\Model\Retention\Read;

final readonly class RetentionPurgeResultModel
{
    /**
     * @param list<string> $storageKeys
     */
    public function __construct(
        public int $purged,
        public array $storageKeys = [],
    ) {
    }
}
