<?php

declare(strict_types=1);

namespace App\Presentation\Console\Auth;

use App\Application\UseCase\User\Action\UserRefreshTokenCleanupUseCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: self::NAME,
    description: 'Delete expired and revoked refresh tokens older than retention',
)]
final class CleanupRefreshTokensConsole extends Command
{
    private const NAME = 'app:auth:cleanup-refresh-tokens';

    public function __construct(
        private readonly UserRefreshTokenCleanupUseCase $refreshTokenCleanupUseCase,
        #[Autowire(service: 'monolog.logger.command')]
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $deletedCount = $this->refreshTokenCleanupUseCase->execute();

        $output->writeln(sprintf('Deleted %d refresh token(s).', $deletedCount));

        if ($deletedCount > 0) {
            $this->logger->info('Refresh tokens cleanup finished.', [
                'command' => self::NAME,
                'deleted' => $deletedCount,
            ]);
        }

        return Command::SUCCESS;
    }
}
