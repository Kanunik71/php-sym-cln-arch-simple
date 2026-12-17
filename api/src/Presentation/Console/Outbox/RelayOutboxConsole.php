<?php

declare(strict_types=1);

namespace App\Presentation\Console\Outbox;

use App\Application\Service\Outbox\Action\OutboxRelayService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:outbox:relay',
    description: 'Deliver pending outbox intents',
)]
final class RelayOutboxConsole extends Command
{
    public function __construct(
        private readonly OutboxRelayService $outboxRelayService,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $processedCount = $this->outboxRelayService->relay();

        $output->writeln(sprintf('Processed %d outbox intent(s).', $processedCount));

        return Command::SUCCESS;
    }
}
