<?php

declare(strict_types=1);

namespace App\Tests\Application\Model\User;

use App\Application\Model\User\Action\UserUpdateModel;
use PHPUnit\Framework\TestCase;

final class UserUpdateModelTest extends TestCase
{
    public function testFromArrayAcceptsProfileWithoutEmail(): void
    {
        $model = UserUpdateModel::fromArray([
            'fname' => 'Jane',
            'lname' => 'Smith',
        ]);

        self::assertSame('Jane', $model->fname);
        self::assertSame('Smith', $model->lname);
    }

    public function testFromArrayIgnoresEmailField(): void
    {
        $model = UserUpdateModel::fromArray([
            'fname' => 'Jane',
            'email' => 'taken@example.com',
        ]);

        self::assertSame('Jane', $model->fname);
        self::assertArrayNotHasKey('email', $model->toArray());
    }
}
