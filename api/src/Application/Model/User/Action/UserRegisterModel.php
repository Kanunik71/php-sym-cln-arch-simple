<?php

declare(strict_types=1);

namespace App\Application\Model\User\Action;

use App\Application\Model\Common\ArrayableModelInterface;
use App\Application\Model\User\UserLocationModel;
use App\Application\Utils\Wire\InputAssertUtils;
use App\Application\ValueObject\Account\AccountNameVo;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\PhoneVo;
use InvalidArgumentException;

final readonly class UserRegisterModel implements ArrayableModelInterface
{
    public function __construct(
        public EmailVo $email,
        public string $password,
        public ?string $fname = null,
        public ?string $lname = null,
        public ?UserLocationModel $location = null,
        public ?PhoneVo $phone = null,
        public ?AccountNameVo $accountName = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        $phone = InputAssertUtils::optionalString($data['phone'] ?? null, 'phone');
        $accountNameRaw = $data['accountName'] ?? null;

        if ($accountNameRaw !== null && !is_string($accountNameRaw)) {
            throw new InvalidArgumentException('Field "accountName" must be a string.');
        }

        return new self(
            email: new EmailVo(InputAssertUtils::requiredString($data['email'] ?? null, 'email')),
            password: InputAssertUtils::requiredPassword($data['password'] ?? null, 'password'),
            fname: InputAssertUtils::optionalString($data['fname'] ?? null, 'fname'),
            lname: InputAssertUtils::optionalString($data['lname'] ?? null, 'lname'),
            location: InputAssertUtils::optionalNestedModel(
                $data['location'] ?? null,
                'location',
                UserLocationModel::fromArray(...),
            ),
            phone: $phone !== null ? new PhoneVo($phone) : null,
            accountName: $accountNameRaw !== null ? new AccountNameVo($accountNameRaw) : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'email' => $this->email->toString(),
            'password' => $this->password,
            'fname' => $this->fname,
            'lname' => $this->lname,
            'location' => $this->location?->toArray(),
            'phone' => $this->phone?->toString(),
            'accountName' => $this->accountName?->toString(),
        ];
    }
}
