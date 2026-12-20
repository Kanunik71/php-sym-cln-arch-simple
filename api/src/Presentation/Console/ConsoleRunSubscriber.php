<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * Logs one structured completion event per console command run.
 *
 * State is keyed by the Command object, so nested commands in a worker
 * (messenger:consume -> RunCommandMessage -> app:*) do not clobber each other.
 */
final class ConsoleRunSubscriber implements EventSubscriberInterface
{
    /** @var array<int, array{run_id: string, started_at_ns: int|float, error: ?Throwable}> */
    private array $runs = [];

    public function __construct(
        #[Autowire(service: 'monolog.logger.command')]
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => 'onCommand',
            ConsoleEvents::ERROR => 'onError',
            ConsoleEvents::TERMINATE => 'onTerminate',
        ];
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();

        if ($command === null) {
            return;
        }

        $this->runs[spl_object_id($command)] = [
            'run_id' => Uuid::v7()->toRfc4122(),
            'started_at_ns' => hrtime(true),
            'error' => null,
        ];
    }

    public function onError(ConsoleErrorEvent $event): void
    {
        $command = $event->getCommand();

        if ($command === null) {
            return;
        }

        $key = spl_object_id($command);

        if (!isset($this->runs[$key])) {
            return;
        }

        $this->runs[$key]['error'] = $event->getError();
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        $command = $event->getCommand();

        if ($command === null) {
            return;
        }

        $key = spl_object_id($command);

        if (!isset($this->runs[$key])) {
            return;
        }

        $state = $this->runs[$key];
        unset($this->runs[$key]);

        $exitCode = $event->getExitCode();
        $error = $state['error'];
        $context = [
            'command' => $command->getName() ?? 'unknown',
            'run_id' => $state['run_id'],
            'outcome' => $error !== null || $exitCode !== Command::SUCCESS ? 'failure' : 'success',
            'exit_code' => $exitCode,
            'duration_ms' => (int) round((hrtime(true) - $state['started_at_ns']) / 1_000_000),
        ];

        if ($error !== null) {
            $context['exception'] = $error;
            $this->logger->error('Console command failed.', $context);

            return;
        }

        $this->logger->debug('Console command finished.', $context);
    }
}
