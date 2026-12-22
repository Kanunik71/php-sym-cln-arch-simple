<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Logging;

use App\Infrastructure\Logging\SafeLoggerAdapter;
use App\Tests\Support\Handler\ThrowingHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SafeLoggerAdapterTest extends TestCase
{
    public function testDelegatesRecordsToWrappedLogger(): void
    {
        $handler = new TestHandler();
        $logger = new SafeLoggerAdapter(new Logger('command', [$handler]));

        $logger->info('Command summary.', ['command' => 'app:test', 'deleted' => 2]);

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('Command summary.', $records[0]->message);
        self::assertSame(['command' => 'app:test', 'deleted' => 2], $records[0]->context);
    }

    public function testSwallowsHandlerFailures(): void
    {
        $logger = new SafeLoggerAdapter(new Logger('command', [new ThrowingHandler()]));

        $logger->info('Command summary.');
        $logger->error('Command failed.', ['exception' => new RuntimeException('boom')]);

        $this->addToAssertionCount(1);
    }
}
