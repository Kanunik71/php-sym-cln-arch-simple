<?php

declare(strict_types=1);

namespace App\Application\Event\Task;

use App\Application\Utils\Wire\InputAssertUtils;
use InvalidArgumentException;

final readonly class TaskCreatedEvent
{
    public function __construct(
        public string $taskId,
        public string $accountId,
        public string $name,
        public ?int $estimateTime,
        public ?string $parentId = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        $estimateTime = $data['estimateTime'] ?? null;

        if ($estimateTime !== null && !is_int($estimateTime)) {
            throw new InvalidArgumentException('Field "estimateTime" must be an integer or null.');
        }

        return new self(
            taskId: InputAssertUtils::requiredString($data['taskId'] ?? null, 'taskId'),
            accountId: InputAssertUtils::requiredUuid($data['accountId'] ?? null, 'accountId'),
            name: InputAssertUtils::requiredString($data['name'] ?? null, 'name'),
            estimateTime: $estimateTime,
            parentId: InputAssertUtils::optionalString($data['parentId'] ?? null, 'parentId'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'taskId' => $this->taskId,
            'accountId' => $this->accountId,
            'name' => $this->name,
            'estimateTime' => $this->estimateTime,
            'parentId' => $this->parentId,
        ];
    }
}
