<?php

declare(strict_types=1);

namespace App\Application\Model\User\Read;

use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Model\Common\FileItemModel;
use App\Application\Utils\Wire\InputAssertUtils;

final readonly class UserLightModel implements ArrayableModelInterface
{
    public const DELETED_DISPLAY_NAME = 'Deleted';

    public function __construct(
        public string $id,
        public string $displayName,
        public ?string $email,
        public ?FileItemModel $avatar = null,
        public bool $deleted = false,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            id: InputAssertUtils::requiredString($data['id'] ?? null, 'id'),
            displayName: InputAssertUtils::requiredString($data['displayName'] ?? null, 'displayName'),
            email: InputAssertUtils::optionalString($data['email'] ?? null, 'email'),
            avatar: InputAssertUtils::optionalNestedModel(
                $data['avatar'] ?? null,
                'avatar',
                FileItemModel::fromArray(...),
            ),
            deleted: InputAssertUtils::requiredBool($data['deleted'] ?? null, 'deleted'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'displayName' => $this->displayName,
            'email' => $this->email,
            'avatar' => $this->avatar?->toArray(),
            'deleted' => $this->deleted,
        ];
    }
}
