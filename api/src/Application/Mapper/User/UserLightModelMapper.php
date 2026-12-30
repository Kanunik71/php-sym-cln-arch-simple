<?php

declare(strict_types=1);

namespace App\Application\Mapper\User;

use App\Application\Mapper\Common\FileItemModelMapper;
use App\Application\Model\User\Read\UserLightModel;
use App\Application\Model\User\UserModel;
use App\Application\Port\File\FileDownloadUrlProviderInterface;

final class UserLightModelMapper
{
    public static function fromModel(UserModel $user, FileDownloadUrlProviderInterface $urlProvider): UserLightModel
    {
        $fullName = trim(($user->fname ?? '').' '.($user->lname ?? ''));
        $email = $user->email->toString();

        return new UserLightModel(
            id: $user->id,
            displayName: $fullName !== '' ? $fullName : $email,
            email: $email,
            avatar: FileItemModelMapper::fromFileId($user->avatarFileId, $urlProvider),
        );
    }

    public static function deleted(string $id): UserLightModel
    {
        return new UserLightModel(
            id: $id,
            displayName: UserLightModel::DELETED_DISPLAY_NAME,
            email: null,
            avatar: null,
            deleted: true,
        );
    }
}
