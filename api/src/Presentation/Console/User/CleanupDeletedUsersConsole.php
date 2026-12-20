<?php

declare(strict_types=1);

namespace App\Presentation\Console\User;

use App\Application\UseCase\User\Action\UserDeletionCleanupUseCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: self::NAME,
    description: 'Purge aggregates and rows of soft-deleted users',
)]
final class CleanupDeletedUsersConsole extends Command
{
    private const NAME = 'app:users:cleanup-deleted';

    public function __construct(
        private readonly UserDeletionCleanupUseCase $userDeletionCleanupUseCase,
        #[Autowire(service: 'monolog.logger.command')]
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->userDeletionCleanupUseCase->execute();

        $output->writeln(sprintf('Purged %d user(s).', $result->purgedUsers));

        if ($result->purgedUsers > 0) {
            $this->logger->info('Deleted users cleanup finished.', [
                'command' => self::NAME,
                'purged' => $result->purgedUsers,
            ]);
        }

        return Command::SUCCESS;
    }
}
