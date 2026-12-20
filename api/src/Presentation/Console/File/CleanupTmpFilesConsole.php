<?php

declare(strict_types=1);

namespace App\Presentation\Console\File;

use App\Application\UseCase\File\Action\FileCleanupTmpUseCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: self::NAME,
    description: 'Delete temporary files older than configured TTL',
)]
final class CleanupTmpFilesConsole extends Command
{
    private const NAME = 'app:files:cleanup-tmp';

    public function __construct(
        private readonly FileCleanupTmpUseCase $cleanupTmpFiles,
        #[Autowire(service: 'monolog.logger.command')]
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $deletedCount = $this->cleanupTmpFiles->execute();

        $output->writeln(sprintf('Deleted %d temporary file(s).', $deletedCount));

        if ($deletedCount > 0) {
            $this->logger->info('Temporary files cleanup finished.', [
                'command' => self::NAME,
                'deleted' => $deletedCount,
            ]);
        }

        return Command::SUCCESS;
    }
}
