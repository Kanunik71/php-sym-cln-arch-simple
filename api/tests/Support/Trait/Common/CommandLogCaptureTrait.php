<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\Common;

use Monolog\Handler\HandlerInterface;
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
        $this->withCommandHandler($handler, $operation);

        return $handler;
    }

    /**
     * Runs the operation with an extra handler attached to the command channel logger.
     *
     * @param callable(): void $operation
     */
    protected function withCommandHandler(HandlerInterface $handler, callable $operation): void
    {
        $logger = $this->commandLogger();
        $logger->pushHandler($handler);

        try {
            $operation();
        } finally {
            $logger->popHandler();
        }
    }

    private function commandLogger(): Logger
    {
        $logger = static::getContainer()->get('monolog.logger.command');
        Assert::assertInstanceOf(Logger::class, $logger);

        return $logger;
    }
}
