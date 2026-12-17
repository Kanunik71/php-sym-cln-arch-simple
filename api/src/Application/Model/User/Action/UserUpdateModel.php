<?php

declare(strict_types=1);

namespace App\Application\Model\User\Action;

use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Model\User\UserLocationModel;
use App\Application\Utils\Wire\InputAssertUtils;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\PhoneVo;

final readonly class UserUpdateModel implements ArrayableModelInterface
{
    public function __construct(
        public ?string $fname,
        public ?string $lname,
        public EmailVo $email,
        public ?string $password = null,
        public ?UserLocationModel $location = null,
        public ?string $avatarFileId = null,
        public ?PhoneVo $phone = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        $phone = InputAssertUtils::optionalString($data['phone'] ?? null, 'phone');

        return new self(
            fname: InputAssertUtils::optionalString($data['fname'] ?? null, 'fname'),
            lname: InputAssertUtils::optionalString($data['lname'] ?? null, 'lname'),
            email: new EmailVo(InputAssertUtils::requiredString($data['email'] ?? null, 'email')),
            password: InputAssertUtils::optionalPassword($data['password'] ?? null, 'password'),
            location: InputAssertUtils::optionalNestedModel(
                $data['location'] ?? null,
                'location',
                UserLocationModel::fromArray(...),
            ),
            avatarFileId: InputAssertUtils::optionalUuid($data['avatarFileId'] ?? null, 'avatarFileId'),
            phone: $phone !== null ? new PhoneVo($phone) : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'fname' => $this->fname,
            'lname' => $this->lname,
            'email' => $this->email->toString(),
            'password' => $this->password,
            'location' => $this->location?->toArray(),
            'avatarFileId' => $this->avatarFileId,
            'phone' => $this->phone?->toString(),
        ];
    }
}
