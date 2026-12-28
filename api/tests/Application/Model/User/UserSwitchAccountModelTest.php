<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\User;

use App\Application\Model\User\Action\UserSwitchAccountModel;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UserSwitchAccountModelTest extends TestCase
{
    public function testParsesAccountId(): void
    {
        $accountId = '00000000-0000-7000-8000-000000000001';

        $model = UserSwitchAccountModel::fromArray(['accountId' => $accountId]);

        self::assertSame($accountId, $model->accountId);
        self::assertSame(['accountId' => $accountId], $model->toArray());
    }

    public function testRejectsMissingOrInvalidAccountId(): void
    {
        foreach ([[], ['accountId' => 'not-a-uuid'], ['accountId' => 42]] as $payload) {
            try {
                UserSwitchAccountModel::fromArray($payload);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Field "accountId" must be a valid UUID.', $exception->getMessage());
            }
        }
    }
}
