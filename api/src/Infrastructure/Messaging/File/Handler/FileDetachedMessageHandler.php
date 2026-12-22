<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\File\Handler;

use App\Application\Event\File\FileDetachedEvent;
use App\Application\UseCase\File\Action\FileDeleteUnreferencedUseCase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class FileDetachedMessageHandler
{
    public function __construct(
        private FileDeleteUnreferencedUseCase $fileDeleteUnreferencedUseCase,
    ) {
    }

    public function __invoke(FileDetachedEvent $event): void
    {
        $this->fileDeleteUnreferencedUseCase->execute($event->fileId);
    }
}
