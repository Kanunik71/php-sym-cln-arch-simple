<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduler;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

#[AsSchedule]
final class AppScheduleProvider implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $cache,
        #[Autowire(param: 'app.scheduler.file_cleanup_cron')]
        private string $fileCleanupCron,
        #[Autowire(param: 'app.scheduler.file_upload_cleanup_cron')]
        private string $fileUploadCleanupCron,
        #[Autowire(param: 'app.scheduler.refresh_token_cleanup_cron')]
        private string $refreshTokenCleanupCron,
        #[Autowire(param: 'app.scheduler.deleted_cleanup_cron')]
        private string $deletedCleanupCron,
        #[Autowire(param: 'app.scheduler.orphan_cleanup_cron')]
        private string $orphanCleanupCron,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            ->add(
                RecurringMessage::cron(
                    $this->fileCleanupCron,
                    new RunCommandMessage('app:files:cleanup-tmp'),
                ),
            )
            ->add(
                RecurringMessage::cron(
                    $this->fileUploadCleanupCron,
                    new RunCommandMessage('app:files:cleanup-uploads'),
                ),
            )
            ->add(
                RecurringMessage::cron(
                    $this->refreshTokenCleanupCron,
                    new RunCommandMessage('app:auth:cleanup-refresh-tokens'),
                ),
            )
            ->add(
                RecurringMessage::every(
                    '1 second',
                    new RunCommandMessage('app:outbox:relay'),
                ),
            )
            ->add(
                RecurringMessage::cron(
                    $this->deletedCleanupCron,
                    new RunCommandMessage('app:data:cleanup-deleted'),
                ),
            )
            ->add(
                RecurringMessage::cron(
                    $this->orphanCleanupCron,
                    new RunCommandMessage('app:orphans:cleanup'),
                ),
            );
    }
}
