<?php

declare(strict_types=1);

namespace App\Presentation\Console\File;

use App\Application\UseCase\File\Action\FileCleanupUploadsUseCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:files:cleanup-uploads',
    description: 'Delete stale upload sessions and purge their staging objects',
)]
final class CleanupUploadsConsole extends Command
{
    public function __construct(
        private readonly FileCleanupUploadsUseCase $cleanupUploads,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $deletedCount = $this->cleanupUploads->execute();

        $output->writeln(sprintf('Deleted %d upload session(s).', $deletedCount));

        return Command::SUCCESS;
    }
}
