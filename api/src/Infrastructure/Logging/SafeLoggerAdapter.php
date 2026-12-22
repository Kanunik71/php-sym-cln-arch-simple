<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

/**
 * Best-effort wrapper for operational logging channels (command, db).
 *
 * A failure of a log handler (for example, an unwritable log file) must never
 * change the outcome of a console command, a cleanup batch, a state transition
 * or a database transaction retry.
 */
final class SafeLoggerAdapter extends AbstractLogger
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (Throwable) {
            // Logging is best-effort: swallow handler failures to keep business flow intact.
        }
    }
}
