<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\Common;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Assert;

trait CommandLogCaptureTrait
{
    /**
     * Runs the operation while capturing records written to the command channel.
     *
     * @param callable(): void $operation
     */
    protected function withCommandLogger(callable $operation): TestHandler
    {
        $handler = new TestHandler();
        $logger = static::getContainer()->get('monolog.logger.command');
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
