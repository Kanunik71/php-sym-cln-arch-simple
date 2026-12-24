<?php

declare(strict_types=1);

namespace App\Application\Event\TaskGroup;

use App\Application\Utils\Wire\InputAssertUtils;

final readonly class TaskGroupRecalculationByTaskRequestedEvent
{
    public function __construct(
        public string $taskId,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): static
    {
        return new self(
            taskId: InputAssertUtils::requiredString($data['taskId'] ?? null, 'taskId'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'taskId' => $this->taskId,
        ];
    }
}
