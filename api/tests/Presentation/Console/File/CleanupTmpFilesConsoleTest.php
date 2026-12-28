<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Console\File;

use App\Application\Model\File\FileModel;
use App\Application\UseCase\File\Action\FileCleanupTmpUseCase;
use App\Presentation\Console\File\CleanupTmpFilesConsole;
use App\Tests\DatabaseTestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Tester\CommandTester;

final class CleanupTmpFilesConsoleTest extends DatabaseTestCase
{
    public function testLogsSummaryOnlyWhenFilesWereDeleted(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $files = [
            $this->bed->uploadTmpImage($accountId, $user->getId()),
            $this->bed->uploadTmpImage($accountId, $user->getId()),
        ];
        $this->bed->expireFiles(array_map(static fn (FileModel $file): string => $file->id, $files));

        $handler = new TestHandler();
        $command = new CleanupTmpFilesConsole(
            $this->bed->get(FileCleanupTmpUseCase::class),
            new Logger('command', [$handler]),
        );
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Deleted 2 temporary file(s).', $tester->getDisplay());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('Temporary files cleanup finished.', $records[0]->message);
        self::assertSame('app:files:cleanup-tmp', $records[0]->context['command']);
        self::assertSame(2, $records[0]->context['deleted']);

        $handler->clear();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Deleted 0 temporary file(s).', $tester->getDisplay());
        self::assertSame([], $handler->getRecords());
    }
}
