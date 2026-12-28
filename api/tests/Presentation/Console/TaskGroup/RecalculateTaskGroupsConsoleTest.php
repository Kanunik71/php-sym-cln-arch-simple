<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Console\TaskGroup;

use App\Application\UseCase\TaskGroup\Action\TaskGroupRecalculateUseCase;
use App\Presentation\Console\TaskGroup\RecalculateTaskGroupsConsole;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Handler\ThrowingHandler;
use App\Tests\Support\Trait\Common\CommandLogCaptureTrait;
use InvalidArgumentException;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class RecalculateTaskGroupsConsoleTest extends DatabaseTestCase
{
    use CommandLogCaptureTrait;

    public function testLogsInfoWhenTaskGroupWasRecalculated(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $group = $this->bed->createTaskGroup($accountId, $user->getId());

        $handler = new TestHandler();
        $command = new RecalculateTaskGroupsConsole(
            $this->bed->get(TaskGroupRecalculateUseCase::class),
            new Logger('command', [$handler]),
        );
        $tester = new CommandTester($command);

        self::assertSame(
            Command::SUCCESS,
            $tester->execute(['id' => $group->id, '--account-id' => $accountId]),
        );
        self::assertStringContainsString('Task group recalculated.', $tester->getDisplay());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('Task group recalculated.', $records[0]->message);
        self::assertSame('app:task-groups:recalculate', $records[0]->context['command']);
        self::assertSame($group->id, $records[0]->context['task_group_id']);
    }

    public function testLogsWarningAndReturnsFailureWhenTaskGroupIsMissing(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $handler = new TestHandler();
        $command = new RecalculateTaskGroupsConsole(
            $this->bed->get(TaskGroupRecalculateUseCase::class),
            new Logger('command', [$handler]),
        );
        $tester = new CommandTester($command);
        $missingId = UidUtils::generateString();

        self::assertSame(
            Command::FAILURE,
            $tester->execute(['id' => $missingId, '--account-id' => $accountId]),
        );
        self::assertStringContainsString('Task group not found.', $tester->getDisplay());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Warning, $records[0]->level);
        self::assertSame('Task group not found.', $records[0]->message);
        self::assertSame('app:task-groups:recalculate', $records[0]->context['command']);
        self::assertSame($missingId, $records[0]->context['task_group_id']);
    }

    public function testReturnsFailureWhenTaskGroupBelongsToAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $group = $this->bed->createTaskGroup($otherAccountId, $user->getId(), 'Foreign group');

        $handler = new TestHandler();
        $command = new RecalculateTaskGroupsConsole(
            $this->bed->get(TaskGroupRecalculateUseCase::class),
            new Logger('command', [$handler]),
        );
        $tester = new CommandTester($command);

        self::assertSame(
            Command::FAILURE,
            $tester->execute(['id' => $group->id, '--account-id' => $accountId]),
        );
        self::assertStringContainsString('Task group not found.', $tester->getDisplay());
        self::assertSame(Level::Warning, $handler->getRecords()[0]->level);
    }

    public function testRejectsMissingOrInvalidAccountId(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $group = $this->bed->createTaskGroup($accountId, $user->getId());

        $command = new RecalculateTaskGroupsConsole(
            $this->bed->get(TaskGroupRecalculateUseCase::class),
            new Logger('command', [new TestHandler()]),
        );

        $this->expectException(InvalidArgumentException::class);

        (new CommandTester($command))->execute(['id' => $group->id]);
    }

    public function testLoggingFailureDoesNotChangeCommandOutcome(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $missingId = UidUtils::generateString();
        $exitCode = null;
        $display = '';

        $this->withCommandHandler(new ThrowingHandler(), function () use ($missingId, $accountId, &$exitCode, &$display): void {
            $tester = new CommandTester($this->bed->get(RecalculateTaskGroupsConsole::class));
            $exitCode = $tester->execute(['id' => $missingId, '--account-id' => $accountId]);
            $display = $tester->getDisplay();
        });

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Task group not found.', $display);
    }
}
