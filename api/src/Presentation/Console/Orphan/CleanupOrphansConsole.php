<?php

declare(strict_types=1);

namespace App\Presentation\Console\Orphan;

use App\Application\UseCase\Integrity\Action\OrphanCleanupUseCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: self::NAME,
    description: 'Repair rows referencing missing parent rows',
)]
final class CleanupOrphansConsole extends Command
{
    private const NAME = 'app:orphans:cleanup';

    public function __construct(
        private readonly OrphanCleanupUseCase $orphanCleanupUseCase,
        #[Autowire(service: 'app.logger.command')]
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->orphanCleanupUseCase->execute();

        $output->writeln(sprintf('Repaired %d orphan reference(s).', $result->repaired));

        if ($result->repaired > 0) {
            $this->logger->info('Orphan cleanup finished.', [
                'command' => self::NAME,
                'repaired' => $result->repaired,
            ]);
        }

        return Command::SUCCESS;
    }
}
