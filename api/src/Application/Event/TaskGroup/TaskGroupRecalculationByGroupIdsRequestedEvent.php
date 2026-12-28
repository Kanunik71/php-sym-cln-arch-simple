<?php

declare(strict_types=1);

namespace App\Application\Event\TaskGroup;

use App\Application\Utils\Wire\InputAssertUtils;
use App\Shared\Utils\ArrayUtils;
use InvalidArgumentException;

final readonly class TaskGroupRecalculationByGroupIdsRequestedEvent
{
    /** @var list<string> */
    public array $taskGroupIds;

    /** @param list<string> $taskGroupIds */
    public function __construct(
        public string $accountId,
        array $taskGroupIds,
    ) {
        $this->taskGroupIds = ArrayUtils::uniqueSorted($taskGroupIds);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        $taskGroupIds = $data['taskGroupIds'] ?? null;

        if (!is_array($taskGroupIds) || !array_is_list($taskGroupIds)) {
            throw new InvalidArgumentException('Field "taskGroupIds" must be a list.');
        }

        return new self(
            accountId: InputAssertUtils::requiredUuid($data['accountId'] ?? null, 'accountId'),
            taskGroupIds: array_map(
                static fn (mixed $taskGroupId): string => InputAssertUtils::requiredString($taskGroupId, 'taskGroupIds[]'),
                $taskGroupIds,
            ),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'accountId' => $this->accountId,
            'taskGroupIds' => $this->taskGroupIds,
        ];
    }
}
