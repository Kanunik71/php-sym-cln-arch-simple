<?php

declare(strict_types=1);

namespace App\Presentation\Console\TaskGroup;

use App\Application\UseCase\TaskGroup\Action\TaskGroupRecalculateUseCase;
use App\Application\Utils\Wire\InputAssertUtils;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: self::NAME,
    description: 'Recalculate status of a task group by id',
)]
final class RecalculateTaskGroupsConsole extends Command
{
    private const NAME = 'app:task-groups:recalculate';

    public function __construct(
        private readonly TaskGroupRecalculateUseCase $recalculateTaskGroups,
        #[Autowire(service: 'app.logger.command')]
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::REQUIRED, 'Task group UUID')
            ->addOption('account-id', null, InputOption::VALUE_REQUIRED, 'Account UUID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $taskGroupId = InputAssertUtils::requiredString($input->getArgument('id'), 'id');
        $accountId = InputAssertUtils::requiredUuid($input->getOption('account-id'), 'account-id');

        $recalculated = $this->recalculateTaskGroups->execute(
            taskGroupId: $taskGroupId,
            accountId: $accountId,
        );

        if (!$recalculated) {
            $output->writeln('Task group not found.');
            $this->logger->warning('Task group not found.', [
                'command' => self::NAME,
                'task_group_id' => $taskGroupId,
            ]);

            return Command::FAILURE;
        }

        $output->writeln('Task group recalculated.');
        $this->logger->info('Task group recalculated.', [
            'command' => self::NAME,
            'task_group_id' => $taskGroupId,
        ]);

        return Command::SUCCESS;
    }
}
