<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Event\User\UserUpdatedEvent;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

final class DoctrineOutboxRepositoryTest extends DatabaseTestCase
{
    public function testClaimLeasesRowAndIncrementsAttempts(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil())));

        $now = new DateTimeImmutable();
        $leaseUntil = $now->add(new DateInterval('PT60S'));
        $failureAvailableAt = $now->add(new DateInterval('PT60S'));

        $intents = $this->bed->run(fn (): array => $outbox->claimBatch(
            $now,
            $leaseUntil,
            limit: 10,
            maxAttempts: 10,
            failureAvailableAt: $failureAvailableAt,
        ));

        self::assertCount(1, $intents);
        $row = $this->outboxRow();
        self::assertSame(1, (int) $row['attempts']);
        self::assertSame($leaseUntil->format('Y-m-d H:i:s'), $row['claimed_until']);

        $second = $this->bed->run(fn (): array => $outbox->claimBatch(
            $now,
            $leaseUntil,
            limit: 10,
            maxAttempts: 10,
            failureAvailableAt: $failureAvailableAt,
        ));
        self::assertCount(0, $second, 'Leased row must not be claimed before the lease expires.');

        $later = $leaseUntil->add(new DateInterval('PT1S'));
        $reclaimed = $this->bed->run(fn (): array => $outbox->claimBatch(
            $later,
            $later->add(new DateInterval('PT60S')),
            limit: 10,
            maxAttempts: 10,
            failureAvailableAt: $failureAvailableAt,
        ));
        self::assertCount(1, $reclaimed);
        self::assertSame(2, (int) $this->outboxRow()['attempts']);
    }

    public function testOutcomeIsIgnoredWhenLeaseIsLost(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(fn () => $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil())));

        $now = new DateTimeImmutable();
        $leaseUntil = $now->add(new DateInterval('PT60S'));
        $staleLease = $leaseUntil->add(new DateInterval('PT60S'));

        $intents = $this->bed->run(fn (): array => $outbox->claimBatch(
            $now,
            $leaseUntil,
            limit: 10,
            maxAttempts: 10,
            failureAvailableAt: $now,
        ));
        $id = $intents[0]->id;

        $this->bed->run(fn () => $outbox->markProcessed($id, $staleLease));
        self::assertNull($this->outboxRow()['processed_at']);

        $this->bed->run(fn () => $outbox->markFailed($id, 'error', $now, $staleLease));
        $row = $this->outboxRow();
        self::assertNull($row['last_error']);
        self::assertSame($leaseUntil->format('Y-m-d H:i:s'), $row['claimed_until']);

        $this->bed->run(fn () => $outbox->markProcessed($id, $leaseUntil));
        $row = $this->outboxRow();
        self::assertNotNull($row['processed_at']);
        self::assertNull($row['claimed_until']);
    }

    public function testDeleteProcessedBeforeRespectsLimit(): void
    {
        $outbox = $this->bed->get(OutboxRepositoryInterface::class);
        $this->bed->run(function () use ($outbox): void {
            for ($i = 0; $i < 3; ++$i) {
                $outbox->addMessage(new UserUpdatedEvent(userId: UidUtils::nil()));
            }
        });

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement("UPDATE outbox_messages SET processed_at = now() - interval '30 days'");

        $before = new DateTimeImmutable('-7 days');
        $deletedFirst = $this->bed->run(fn (): int => $outbox->deleteProcessedBefore($before, 2));
        self::assertSame(2, $deletedFirst);

        $deletedSecond = $this->bed->run(fn (): int => $outbox->deleteProcessedBefore($before, 2));
        self::assertSame(1, $deletedSecond);

        $deletedThird = $this->bed->run(fn (): int => $outbox->deleteProcessedBefore($before, 2));
        self::assertSame(0, $deletedThird);
    }

    /**
     * @return array{attempts: int|string, processed_at: mixed, claimed_until: mixed, last_error: mixed}
     */
    private function outboxRow(): array
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $row = $connection->fetchAssociative(
            'SELECT attempts, processed_at, claimed_until, last_error FROM outbox_messages LIMIT 1',
        );
        self::assertIsArray($row);

        $attempts = $row['attempts'] ?? null;
        if (!is_int($attempts) && !is_string($attempts)) {
            self::fail('outbox_messages.attempts must be an int or a string.');
        }

        return [
            'attempts' => $attempts,
            'processed_at' => $row['processed_at'] ?? null,
            'claimed_until' => $row['claimed_until'] ?? null,
            'last_error' => $row['last_error'] ?? null,
        ];
    }
}
