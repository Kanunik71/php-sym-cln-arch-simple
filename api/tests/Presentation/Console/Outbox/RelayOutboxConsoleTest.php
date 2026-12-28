<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Console\Outbox;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\UseCase\Outbox\Action\OutboxRelayUseCase;
use App\Presentation\Console\Outbox\RelayOutboxConsole;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Tester\CommandTester;

final class RelayOutboxConsoleTest extends DatabaseTestCase
{
    public function testLogsSummaryOnlyWhenIntentsWereProcessed(): void
    {
        $user = $this->bed->seedDefaultUser();
        $outbox = $this->bed->get(OutboxWriterInterface::class);
        $this->bed->run(fn () => $outbox->addMessage(
            OutboxTypeEnum::UserUpdated,
            new UserUpdatedEvent(userId: $user->getId(), accountId: UidUtils::nil()),
        ));

        $handler = new TestHandler();
        $command = new RelayOutboxConsole(
            $this->bed->get(OutboxRelayUseCase::class),
            new Logger('command', [$handler]),
        );
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Processed 1 outbox intent(s).', $tester->getDisplay());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('Outbox relay finished.', $records[0]->message);
        self::assertSame('app:outbox:relay', $records[0]->context['command']);
        self::assertSame(1, $records[0]->context['processed']);

        $handler->clear();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Processed 0 outbox intent(s).', $tester->getDisplay());
        self::assertSame([], $handler->getRecords());
    }
}
