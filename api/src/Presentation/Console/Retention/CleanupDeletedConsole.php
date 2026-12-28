<?php

declare(strict_types=1);

namespace App\Presentation\Console\Retention;

use App\Application\UseCase\Retention\Action\DeletedCleanupUseCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: self::NAME,
    description: 'Purge soft-deleted records older than the retention window',
)]
final class CleanupDeletedConsole extends Command
{
    private const NAME = 'app:data:cleanup-deleted';

    public function __construct(
        private readonly DeletedCleanupUseCase $deletedCleanupUseCase,
        #[Autowire(service: 'app.logger.command')]
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $purged = $this->deletedCleanupUseCase->execute();

        $output->writeln(sprintf('Purged %d record(s).', $purged));

        if ($purged > 0) {
            $this->logger->info('Deleted data cleanup finished.', [
                'command' => self::NAME,
                'purged' => $purged,
            ]);
        }

        return Command::SUCCESS;
    }
}
