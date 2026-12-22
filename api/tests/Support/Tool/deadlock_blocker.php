<?php

declare(strict_types=1);

namespace App\Tests\Support\Tool;

use App\Infrastructure\Persistence\Doctrine\Entity\TaskEntity;
use PDO;
use RuntimeException;
use Throwable;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$rawPayload = $argv[1] ?? '';
$payload = json_decode($rawPayload, true, flags: JSON_THROW_ON_ERROR);

if (!is_array($payload)) {
    throw new RuntimeException('Payload must be a JSON object.');
}

$dsn = $payload['dsn'] ?? null;
$user = $payload['user'] ?? null;
$password = $payload['password'] ?? null;
$holdId = $payload['holdId'] ?? null;
$waitId = $payload['waitId'] ?? null;

if (!is_string($dsn) || !is_string($user) || !is_string($password) || !is_string($holdId) || !is_string($waitId)) {
    throw new RuntimeException('Payload must contain dsn, user, password, holdId and waitId.');
}

$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
// The blocker must not be the deadlock victim: only the application process
// detects and aborts its own transaction.
$pdo->exec("SET deadlock_timeout = '5s'");

$lockSql = strtr(
    'SELECT 1 FROM {table} WHERE {id} = CAST(:id AS UUID) FOR UPDATE',
    [
        '{id}' => TaskEntity::COLUMN_ID,
        '{table}' => TaskEntity::TABLE,
    ],
);

$lock = static function (string $id) use ($pdo, $lockSql): void {
    $statement = $pdo->prepare($lockSql);
    if ($statement === false) {
        throw new RuntimeException('Failed to prepare the blocker lock query.');
    }
    $statement->execute(['id' => $id]);
    $statement->fetchColumn();
};

try {
    $pdo->beginTransaction();
    $lock($holdId);

    fwrite(STDOUT, "LOCKED\n");
    fflush(STDOUT);

    if (fgets(STDIN) === false) {
        throw new RuntimeException('No GO signal received.');
    }

    $lock($waitId);
    $pdo->rollBack();

    fwrite(STDOUT, "DONE\n");
    fflush(STDOUT);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        try {
            $pdo->rollBack();
        } catch (Throwable) {
            // The blocker is a best-effort helper; report the original failure below.
        }
    }

    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
