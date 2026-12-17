<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\File\Handler;

use App\Application\Event\File\FileReleasedEvent;
use App\Application\Service\File\Lifecycle\FileReleaseService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class FileReleasedMessageHandler
{
    public function __construct(
        private FileReleaseService $fileReleaseService,
    ) {
    }

    public function __invoke(FileReleasedEvent $event): void
    {
        $this->fileReleaseService->execute($event->fileId);
    }
}
