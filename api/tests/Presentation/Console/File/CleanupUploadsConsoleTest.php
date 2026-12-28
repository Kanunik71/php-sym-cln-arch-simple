<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Console\File;

use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\UseCase\File\Action\FileCleanupUploadsUseCase;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Presentation\Console\File\CleanupUploadsConsole;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Tester\CommandTester;

final class CleanupUploadsConsoleTest extends DatabaseTestCase
{
    public function testLogsSummaryOnlyWhenUploadSessionsWereDeleted(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel('photo.jpg', strlen($bytes), 'image/jpeg'),
            userId: $user->getId(),
            accountId: $accountId,
        );
        $this->bed->get(FileStorageInterface::class)->write($ticket->key, $bytes);
        $this->bed->expireUpload($ticket->uploadId);

        $handler = new TestHandler();
        $command = new CleanupUploadsConsole(
            $this->bed->get(FileCleanupUploadsUseCase::class),
            new Logger('command', [$handler]),
        );
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Deleted 1 upload session(s).', $tester->getDisplay());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('Upload sessions cleanup finished.', $records[0]->message);
        self::assertSame('app:files:cleanup-uploads', $records[0]->context['command']);
        self::assertSame(1, $records[0]->context['deleted']);

        $handler->clear();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Deleted 0 upload session(s).', $tester->getDisplay());
        self::assertSame([], $handler->getRecords());
    }
}
