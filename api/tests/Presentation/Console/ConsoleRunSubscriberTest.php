<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Console;

use App\Infrastructure\Logging\SafeLoggerAdapter;
use App\Presentation\Console\ConsoleRunSubscriber;
use App\Tests\Support\Handler\ThrowingHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Uid\Uuid;

final class ConsoleRunSubscriberTest extends TestCase
{
    public function testLogsSuccessfulRunAtDebug(): void
    {
        [$subscriber, $handler] = $this->subscriber();
        $command = new Command('app:test');
        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $record = $this->singleRecord($handler);
        self::assertSame(Level::Debug, $record->level);
        self::assertSame('Console command finished.', $record->message);
        self::assertSame('app:test', $record->context['command']);
        self::assertSame('success', $record->context['outcome']);
        self::assertSame(Command::SUCCESS, $record->context['exit_code']);
        self::assertIsInt($record->context['duration_ms']);
        self::assertGreaterThanOrEqual(0, $record->context['duration_ms']);
        self::assertIsString($record->context['run_id']);
        self::assertTrue(Uuid::isValid($record->context['run_id']));
        self::assertArrayNotHasKey('exception', $record->context);
    }

    public function testLogsUncaughtExceptionAtError(): void
    {
        [$subscriber, $handler] = $this->subscriber();
        $command = new Command('app:test');
        $input = new ArrayInput([]);
        $output = new BufferedOutput();
        $exception = new RuntimeException('boom');

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onError(new ConsoleErrorEvent($input, $output, $exception, $command));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::FAILURE));

        $record = $this->singleRecord($handler);
        self::assertSame(Level::Error, $record->level);
        self::assertSame('Console command failed.', $record->message);
        self::assertSame('failure', $record->context['outcome']);
        self::assertSame(Command::FAILURE, $record->context['exit_code']);
        self::assertSame($exception, $record->context['exception']);
    }

    public function testFailureWithoutExceptionStaysDebug(): void
    {
        [$subscriber, $handler] = $this->subscriber();
        $command = new Command('app:test');
        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::FAILURE));

        $record = $this->singleRecord($handler);
        self::assertSame(Level::Debug, $record->level);
        self::assertSame('failure', $record->context['outcome']);
        self::assertSame(Command::FAILURE, $record->context['exit_code']);
        self::assertArrayNotHasKey('exception', $record->context);
    }

    public function testEachRunGetsNewRunId(): void
    {
        [$subscriber, $handler] = $this->subscriber();
        $command = new Command('app:test');
        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        for ($i = 0; $i < 2; ++$i) {
            $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
            $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));
        }

        $records = $handler->getRecords();
        self::assertCount(2, $records);
        self::assertNotSame($records[0]->context['run_id'], $records[1]->context['run_id']);
    }

    public function testLogsServiceCommand(): void
    {
        [$subscriber, $handler] = $this->subscriber();
        $command = new Command('cache:clear');
        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $record = $this->singleRecord($handler);
        self::assertSame(Level::Debug, $record->level);
        self::assertSame('cache:clear', $record->context['command']);
    }

    public function testNestedCommandsKeepIndependentState(): void
    {
        [$subscriber, $handler] = $this->subscriber();
        $outer = new Command('messenger:consume');
        $inner = new Command('app:outbox:relay');
        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($outer, $input, $output));
        $subscriber->onCommand(new ConsoleCommandEvent($inner, $input, $output));
        $subscriber->onTerminate(new ConsoleTerminateEvent($inner, $input, $output, Command::SUCCESS));
        $subscriber->onTerminate(new ConsoleTerminateEvent($outer, $input, $output, Command::SUCCESS));

        $records = $handler->getRecords();
        self::assertCount(2, $records);
        self::assertSame('app:outbox:relay', $records[0]->context['command']);
        self::assertSame('messenger:consume', $records[1]->context['command']);
        self::assertSame('success', $records[0]->context['outcome']);
        self::assertSame('success', $records[1]->context['outcome']);
        self::assertNotSame($records[0]->context['run_id'], $records[1]->context['run_id']);
    }

    public function testNestedErrorDoesNotCorruptOuterState(): void
    {
        [$subscriber, $handler] = $this->subscriber();
        $outer = new Command('messenger:consume');
        $inner = new Command('app:outbox:relay');
        $input = new ArrayInput([]);
        $output = new BufferedOutput();
        $exception = new RuntimeException('inner failed');

        $subscriber->onCommand(new ConsoleCommandEvent($outer, $input, $output));
        $subscriber->onCommand(new ConsoleCommandEvent($inner, $input, $output));
        $subscriber->onError(new ConsoleErrorEvent($input, $output, $exception, $inner));
        $subscriber->onTerminate(new ConsoleTerminateEvent($inner, $input, $output, Command::FAILURE));
        $subscriber->onTerminate(new ConsoleTerminateEvent($outer, $input, $output, Command::SUCCESS));

        $records = $handler->getRecords();
        self::assertCount(2, $records);
        self::assertSame(Level::Error, $records[0]->level);
        self::assertSame('app:outbox:relay', $records[0]->context['command']);
        self::assertSame($exception, $records[0]->context['exception']);
        self::assertSame(Level::Debug, $records[1]->level);
        self::assertSame('messenger:consume', $records[1]->context['command']);
        self::assertSame('success', $records[1]->context['outcome']);
        self::assertArrayNotHasKey('exception', $records[1]->context);
    }

    public function testErrorAndTerminateWithoutActiveRunAreIgnored(): void
    {
        [$subscriber, $handler] = $this->subscriber();
        $command = new Command('app:missing');
        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $subscriber->onError(new ConsoleErrorEvent($input, $output, new RuntimeException('missing'), null));
        $subscriber->onError(new ConsoleErrorEvent($input, $output, new RuntimeException('missing'), $command));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::FAILURE));

        self::assertSame([], $handler->getRecords());
    }

    public function testLoggingFailureDoesNotBreakTermination(): void
    {
        $subscriber = new ConsoleRunSubscriber(new SafeLoggerAdapter(new Logger('command', [new ThrowingHandler()])));
        $command = new Command('app:test');
        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onError(new ConsoleErrorEvent($input, $output, new RuntimeException('boom'), $command));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::FAILURE));

        $this->addToAssertionCount(1);
    }

    /**
     * @return array{ConsoleRunSubscriber, TestHandler}
     */
    private function subscriber(): array
    {
        $handler = new TestHandler();
        $logger = new Logger('command', [$handler]);

        return [new ConsoleRunSubscriber($logger), $handler];
    }

    private function singleRecord(TestHandler $handler): LogRecord
    {
        $records = $handler->getRecords();
        self::assertCount(1, $records);

        return $records[0];
    }
}
