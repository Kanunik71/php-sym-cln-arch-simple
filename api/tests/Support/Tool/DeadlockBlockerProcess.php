<?php

declare(strict_types=1);

namespace App\Tests\Support\Tool;

use Doctrine\DBAL\Connection;
use RuntimeException;

/**
 * Child process holding one task row lock and waiting for the other one to
 * reproduce a deterministic PostgreSQL deadlock with the application process.
 */
final class DeadlockBlockerProcess
{
    private const TIMEOUT_SECONDS = 10;

    /** @var resource|null */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $stdout = '';

    private string $stderr = '';

    public function __construct(Connection $connection, private readonly string $holdId, private readonly string $waitId)
    {
        $params = $connection->getParams();
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $params['host'] ?? '127.0.0.1',
            $params['port'] ?? 5432,
            $params['dbname'] ?? '',
        );

        $payload = json_encode(
            [
                'dsn' => $dsn,
                'user' => $params['user'] ?? '',
                'password' => $params['password'] ?? '',
                'holdId' => $this->holdId,
                'waitId' => $this->waitId,
            ],
            JSON_THROW_ON_ERROR,
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__.'/deadlock_blocker.php', $payload], $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('Failed to start the deadlock blocker process.');
        }

        $this->process = $process;
        $this->pipes = $pipes;
        stream_set_blocking($this->pipes[1], false);
        stream_set_blocking($this->pipes[2], false);
    }

    public function waitFor(string $line): void
    {
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;

        while (microtime(true) < $deadline) {
            $this->drainOutput();

            if (str_contains($this->stdout, $line."\n")) {
                return;
            }

            usleep(10_000);
        }

        throw new RuntimeException(sprintf('Deadlock blocker did not report "%s". stdout: "%s", stderr: "%s".', $line, trim($this->stdout), trim($this->stderr)));
    }

    public function sendGo(): void
    {
        fwrite($this->pipes[0], "GO\n");
        fflush($this->pipes[0]);
    }

    public function close(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];

        if ($this->process === null) {
            return;
        }

        $status = proc_get_status($this->process);
        if ($status['running']) {
            proc_terminate($this->process);
        }
        proc_close($this->process);
        $this->process = null;
    }

    private function drainOutput(): void
    {
        if ($this->pipes === []) {
            return;
        }

        $out = stream_get_contents($this->pipes[1]);
        if (is_string($out)) {
            $this->stdout .= $out;
        }
        $err = stream_get_contents($this->pipes[2]);
        if (is_string($err)) {
            $this->stderr .= $err;
        }
    }
}
