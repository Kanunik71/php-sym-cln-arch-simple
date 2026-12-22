<?php

declare(strict_types=1);

namespace App\Tests\Support\Handler;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\LogRecord;
use RuntimeException;

final class ThrowingHandler extends AbstractProcessingHandler
{
    protected function write(LogRecord $record): void
    {
        throw new RuntimeException('Log write failed.');
    }
}
