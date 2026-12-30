<?php

declare(strict_types=1);

namespace App\Tests\Support\Trait\Model;

use App\Application\Model\User\Read\UserLightModel;
use App\Tests\Support\TestBed;

trait AssertsUserLightModelTrait
{
    /** @var TestBed */
    protected $bed;

    private function assertUserLightModelMatches(string $userId, UserLightModel $model): void
    {
        $user = $this->bed->findUserById($userId);
        $this->assertNotNull($user);
        $fullName = trim(($user->fname ?? '').' '.($user->lname ?? ''));
        $email = $user->email->toString();

        $this->assertSame($userId, $model->id);
        $this->assertSame($fullName !== '' ? $fullName : $email, $model->displayName);
        $this->assertSame($email, $model->email);
        $this->assertFalse($model->deleted);

        if ($user->avatarFileId === null) {
            $this->assertNull($model->avatar);
        } else {
            $this->assertNotNull($model->avatar);
            $this->assertSame($user->avatarFileId, $model->avatar->id);
            $this->assertStringContainsString($user->avatarFileId, $model->avatar->url);
        }
    }
}
