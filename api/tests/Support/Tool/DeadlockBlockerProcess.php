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

    private string $stdoutFile;

    private string $stderrFile;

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

        $stdoutFile = tempnam(sys_get_temp_dir(), 'deadlock_blocker_stdout_');
        $stderrFile = tempnam(sys_get_temp_dir(), 'deadlock_blocker_stderr_');

        if ($stdoutFile === false || $stderrFile === false) {
            throw new RuntimeException('Failed to create deadlock blocker output files.');
        }

        $this->stdoutFile = $stdoutFile;
        $this->stderrFile = $stderrFile;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $this->stdoutFile, 'w'],
            2 => ['file', $this->stderrFile, 'w'],
        ];

        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__.'/deadlock_blocker.php', $payload], $descriptors, $pipes);

        if (!is_resource($process)) {
            $this->removeOutputFiles();

            throw new RuntimeException('Failed to start the deadlock blocker process.');
        }

        $this->process = $process;
        $this->pipes = $pipes;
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

        $this->drainOutput();

        throw new RuntimeException(sprintf('Deadlock blocker did not report "%s". stdout: "%s", stderr: "%s".', $line, trim($this->stdout), trim($this->stderr)));
    }

    public function sendGo(): void
    {
        $stdin = $this->pipes[0] ?? null;

        if (!is_resource($stdin)) {
            throw new RuntimeException('Deadlock blocker stdin pipe is not available.');
        }

        fwrite($stdin, "GO\n");
        fflush($stdin);
    }

    public function close(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];

        if ($this->process !== null) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                proc_terminate($this->process);
            }
            proc_close($this->process);
            $this->process = null;
        }

        $this->removeOutputFiles();
    }

    private function drainOutput(): void
    {
        $out = @file_get_contents($this->stdoutFile);
        if (is_string($out)) {
            $this->stdout = $out;
        }
        $err = @file_get_contents($this->stderrFile);
        if (is_string($err)) {
            $this->stderr = $err;
        }
    }

    private function removeOutputFiles(): void
    {
        if (is_file($this->stdoutFile)) {
            @unlink($this->stdoutFile);
        }
        if (is_file($this->stderrFile)) {
            @unlink($this->stderrFile);
        }
    }
}
