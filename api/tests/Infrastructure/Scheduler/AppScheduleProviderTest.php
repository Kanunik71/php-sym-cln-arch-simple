<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Scheduler;

use App\Infrastructure\Scheduler\AppScheduleProvider;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Contracts\Cache\CacheInterface;

final class AppScheduleProviderTest extends TestCase
{
    public function testSchedulesDeletedCleanupInsteadOfLegacyUsersCleanup(): void
    {
        $provider = new AppScheduleProvider(
            cache: $this->createMock(CacheInterface::class),
            fileCleanupCron: '*/10 * * * *',
            fileUploadCleanupCron: '*/10 * * * *',
            refreshTokenCleanupCron: '30 3 * * *',
            deletedCleanupCron: '15 * * * *',
            orphanCleanupCron: '0 * * * *',
        );

        $schedule = $provider->getSchedule();
        $commands = [];

        foreach ($schedule->getRecurringMessages() as $recurringMessage) {
            $context = new MessageContext(
                name: 'default',
                id: $recurringMessage->getId(),
                trigger: $recurringMessage->getTrigger(),
                triggeredAt: new DateTimeImmutable(),
            );

            foreach ($recurringMessage->getMessages($context) as $message) {
                if ($message instanceof RunCommandMessage) {
                    $commands[] = $message->input;
                }
            }
        }

        self::assertContains('app:data:cleanup-deleted', $commands);
        self::assertContains('app:files:cleanup-tmp', $commands);
        self::assertContains('app:files:cleanup-uploads', $commands);
        self::assertContains('app:auth:cleanup-refresh-tokens', $commands);
        self::assertContains('app:orphans:cleanup', $commands);
        self::assertNotContains('app:users:cleanup-deleted', $commands);
    }
}
