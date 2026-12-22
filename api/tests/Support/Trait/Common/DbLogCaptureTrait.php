<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\Common;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Assert;

trait DbLogCaptureTrait
{
    /**
     * Runs the operation while capturing records written to the db channel.
     *
     * @param callable(): void $operation
     */
    protected function withDbLogger(callable $operation): TestHandler
    {
        $handler = new TestHandler();
        $logger = static::getContainer()->get('monolog.logger.db');
        Assert::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($handler);

        try {
            $operation();
        } finally {
            $logger->popHandler();
        }

        return $handler;
    }
}
