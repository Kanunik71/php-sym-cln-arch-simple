<?php

declare(strict_types=1);

namespace App\Application\Model\TaskGroup\Action;

use App\Application\Exception\ValidationException;
use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Utils\Collection\ArrayUtils;
use App\Application\Utils\Wire\InputAssertUtils;

final readonly class TaskGroupCreateModel implements ArrayableModelInterface
{
    public const MAX_TASK_IDS = 500;

    /** @var list<string> */
    public array $taskIds;

    /**
     * @param list<string> $taskIds
     */
    public function __construct(
        public string $name,
        array $taskIds = [],
    ) {
        $this->taskIds = ArrayUtils::uniquePreservingOrder($taskIds);

        if (count($this->taskIds) > self::MAX_TASK_IDS) {
            throw new ValidationException(sprintf('Field "taskIds" must not contain more than %d items.', self::MAX_TASK_IDS));
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            name: InputAssertUtils::requiredString($data['name'] ?? null, 'name'),
            taskIds: InputAssertUtils::optionalUuidList($data['taskIds'] ?? null, 'taskIds') ?? [],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'taskIds' => $this->taskIds,
        ];
    }
}
