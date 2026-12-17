<?php

declare(strict_types=1);

namespace App\Presentation\Console\User;

use App\Application\UseCase\User\Action\UserDeletionCleanupUseCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:users:cleanup-deleted',
    description: 'Purge aggregates and rows of soft-deleted users',
)]
final class CleanupDeletedUsersConsole extends Command
{
    public function __construct(
        private readonly UserDeletionCleanupUseCase $userDeletionCleanupUseCase,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->userDeletionCleanupUseCase->execute();

        $output->writeln(sprintf('Purged %d user(s).', $result->purgedUsers));

        return Command::SUCCESS;
    }
}
