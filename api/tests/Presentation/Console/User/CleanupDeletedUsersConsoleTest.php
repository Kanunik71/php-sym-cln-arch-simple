<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Console\User;

use App\Application\UseCase\User\Action\UserDeleteUseCase;
use App\Application\UseCase\User\Action\UserDeletionCleanupUseCase;
use App\Presentation\Console\User\CleanupDeletedUsersConsole;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Handler\ThrowingHandler;
use App\Tests\Support\Trait\Common\CommandLogCaptureTrait;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Tester\CommandTester;

final class CleanupDeletedUsersConsoleTest extends DatabaseTestCase
{
    use CommandLogCaptureTrait;

    public function testLogsSummaryOnlyWhenUsersWerePurged(): void
    {
        $user = $this->bed->createUser(email: 'cleanup-console@example.com');
        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $user->getId(),
            currentUserId: $user->getId(),
        );

        $handler = new TestHandler();
        $command = new CleanupDeletedUsersConsole(
            $this->bed->get(UserDeletionCleanupUseCase::class),
            new Logger('command', [$handler]),
        );
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Purged 1 user(s).', $tester->getDisplay());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('Deleted users cleanup finished.', $records[0]->message);
        self::assertSame('app:users:cleanup-deleted', $records[0]->context['command']);
        self::assertSame(1, $records[0]->context['purged']);

        $handler->clear();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Purged 0 user(s).', $tester->getDisplay());
        self::assertSame([], $handler->getRecords());
    }

    public function testLoggingFailureDoesNotChangeCommandOutcome(): void
    {
        $user = $this->bed->createUser(email: 'cleanup-log-failure@example.com');
        $this->bed->get(UserDeleteUseCase::class)->execute(
            userId: $user->getId(),
            currentUserId: $user->getId(),
        );

        $exitCode = null;
        $display = '';

        $this->withCommandHandler(new ThrowingHandler(), function () use (&$exitCode, &$display): void {
            $tester = new CommandTester($this->bed->get(CleanupDeletedUsersConsole::class));
            $exitCode = $tester->execute([]);
            $display = $tester->getDisplay();
        });

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Purged 1 user(s).', $display);
    }
}
