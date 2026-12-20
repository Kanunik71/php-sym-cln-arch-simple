<?php

declare(strict_types=1);

namespace App\Presentation\Console\File;

use App\Application\UseCase\File\Action\FileCleanupUploadsUseCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: self::NAME,
    description: 'Delete stale upload sessions and purge their staging objects',
)]
final class CleanupUploadsConsole extends Command
{
    private const NAME = 'app:files:cleanup-uploads';

    public function __construct(
        private readonly FileCleanupUploadsUseCase $cleanupUploads,
        #[Autowire(service: 'monolog.logger.command')]
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $deletedCount = $this->cleanupUploads->execute();

        $output->writeln(sprintf('Deleted %d upload session(s).', $deletedCount));

        if ($deletedCount > 0) {
            $this->logger->info('Upload sessions cleanup finished.', [
                'command' => self::NAME,
                'deleted' => $deletedCount,
            ]);
        }

        return Command::SUCCESS;
    }
}
