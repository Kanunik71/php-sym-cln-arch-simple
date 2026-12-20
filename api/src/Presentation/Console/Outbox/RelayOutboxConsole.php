<?php

declare(strict_types=1);

namespace App\Presentation\Console\Outbox;

use App\Application\UseCase\Outbox\Action\OutboxRelayUseCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: self::NAME,
    description: 'Deliver pending outbox intents',
)]
final class RelayOutboxConsole extends Command
{
    private const NAME = 'app:outbox:relay';

    public function __construct(
        private readonly OutboxRelayUseCase $outboxRelayUseCase,
        #[Autowire(service: 'monolog.logger.command')]
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $processedCount = $this->outboxRelayUseCase->relay();

        $output->writeln(sprintf('Processed %d outbox intent(s).', $processedCount));

        if ($processedCount > 0) {
            $this->logger->info('Outbox relay finished.', [
                'command' => self::NAME,
                'processed' => $processedCount,
            ]);
        }

        return Command::SUCCESS;
    }
}
