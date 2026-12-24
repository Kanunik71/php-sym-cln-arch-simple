<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Action;

use App\Application\Enum\File\FileUploadStatusEnum;
use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\StoragePurgeEvent;
use App\Application\Model\File\FileModel;
use App\Application\Model\Outbox\OutboxMessageModel;
use App\Application\Port\File\FileUploadRepositoryInterface;
use App\Application\Port\Outbox\OutboxWriterInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Utils\Collection\BatchUtils;
use App\Shared\Utils\DateUtils;
use App\Shared\Utils\JitterUtils;
use DateTimeImmutable;

/**
 * Deletes stale upload sessions in short batches and queues storage purges for
 * their staging/final keys. On S3 an additional lifecycle rule on tmp/ acts as
 * a backstop for objects that never reached the database purge path.
 */
final readonly class FileCleanupUploadsUseCase
{
    public function __construct(
        private FileUploadRepositoryInterface $uploadRepository,
        private OutboxWriterInterface $outboxRepository,
        private TransactionManagerInterface $transactionManager,
        private int $completedRetentionHours = 24,
        private int $confirmingStaleSeconds = 300,
        private int $batchSize = 500,
        private int $batchJitterMs = 100,
    ) {
    }

    public function execute(): int
    {
        return BatchUtils::drain(function (): int {
            $now = new DateTimeImmutable();
            $staleBefore = DateUtils::subSeconds($now, $this->confirmingStaleSeconds);
            $completedBefore = DateUtils::subHours($now, $this->completedRetentionHours);

            $deleted = $this->transactionManager->run(
                function () use ($now, $staleBefore, $completedBefore): int {
                    $items = $this->uploadRepository->deleteExpiredBatch(
                        $now,
                        $staleBefore,
                        $completedBefore,
                        $this->batchSize,
                    );
                    $storageKeys = [];

                    foreach ($items as $item) {
                        if ($item->status === FileUploadStatusEnum::Completed) {
                            continue;
                        }

                        $storageKeys[] = $item->stagingKey;
                        $storageKeys[] = FileModel::storageKey($item->id);
                    }

                    if ($storageKeys !== []) {
                        $this->outboxRepository->addMessages(array_map(
                            static fn (string $storageKey): OutboxMessageModel => new OutboxMessageModel(
                                OutboxTypeEnum::StoragePurge,
                                new StoragePurgeEvent(storageKey: $storageKey),
                            ),
                            $storageKeys,
                        ));
                    }

                    return count($items);
                },
            );

            if ($deleted > 0) {
                JitterUtils::pause($this->batchJitterMs);
            }

            return $deleted;
        });
    }
}
