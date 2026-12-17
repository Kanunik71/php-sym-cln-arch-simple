<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Enum\File\FileStatusEnum;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\UseCase\User\Action\UserUpdateUseCase;
use App\Tests\DatabaseTestCase;

final class FileUploadTmpUseCaseTest extends DatabaseTestCase
{
    public function testUploadCreatesTemporaryFileInStorage(): void
    {
        $user = $this->bed->seedDefaultUser();
        $file = $this->bed->uploadTmpImage($user->getId());

        $this->assertSame(FileStatusEnum::Temporary, $file->status);
        $this->assertSame('files/'.$file->id, $file->storageKey);
    }

    public function testUpdateUserPromotesAvatarFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $file = $this->bed->uploadTmpImage($user->getId());

        $updateUser = $this->bed->get(UserUpdateUseCase::class);
        $result = $updateUser->execute(
            new UserUpdateModel(
                fname: $user->getFname(),
                lname: $user->getLname(),
                avatarFileId: $file->id,
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
        );

        $this->assertNotNull($result->avatar);
        $this->assertSame($file->id, $result->avatar->id);

        $this->bed->clear();
        $promoted = $this->bed->findFileById($file->id);
        $this->assertNotNull($promoted);
        $this->assertSame(FileStatusEnum::Permanent, $promoted->status);
    }
}
