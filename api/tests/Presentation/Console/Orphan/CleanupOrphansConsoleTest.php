<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Console\Orphan;

use App\Presentation\Console\Orphan\CleanupOrphansConsole;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\CommandLogCaptureTrait;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Level;
use Symfony\Component\Console\Tester\CommandTester;

final class CleanupOrphansConsoleTest extends DatabaseTestCase
{
    use CommandLogCaptureTrait;

    public function testLogsSummaryOnlyWhenOrphansWereRepaired(): void
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement(
            'INSERT INTO asset_task (asset_id, task_id) VALUES (CAST(:assetId AS uuid), CAST(:taskId AS uuid))',
            [
                'assetId' => '01900000-0000-7000-8000-000000000001',
                'taskId' => '01900000-0000-7000-8000-000000000002',
            ],
        );

        $tester = new CommandTester($this->bed->get(CleanupOrphansConsole::class));
        $handler = $this->withCommandLogger(function () use ($tester): void {
            self::assertSame(0, $tester->execute([]));
        });

        self::assertStringContainsString('Repaired 1 orphan reference(s).', $tester->getDisplay());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('Orphan cleanup finished.', $records[0]->message);
        self::assertSame('app:orphans:cleanup', $records[0]->context['command']);
        self::assertSame(1, $records[0]->context['repaired']);

        $emptyHandler = $this->withCommandLogger(function () use ($tester): void {
            self::assertSame(0, $tester->execute([]));
        });
        self::assertStringContainsString('Repaired 0 orphan reference(s).', $tester->getDisplay());
        self::assertSame([], $emptyHandler->getRecords());
    }
}
