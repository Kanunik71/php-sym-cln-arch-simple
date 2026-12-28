<?php

declare(strict_types=1);

namespace App\Application\Exception;

enum ErrorCodeEnum: string
{
    case UserAlreadyExists = 'USER_ALREADY_EXISTS';
    case UserNotFound = 'USER_NOT_FOUND';
    case UnauthorizedUserAccess = 'UNAUTHORIZED_USER_ACCESS';
    case InvalidCredentials = 'INVALID_CREDENTIALS';
    case InvalidRefreshToken = 'INVALID_REFRESH_TOKEN';
    case TaskNotFound = 'TASK_NOT_FOUND';
    case UnauthorizedTaskAccess = 'UNAUTHORIZED_TASK_ACCESS';
    case InvalidTaskStatusTransition = 'INVALID_TASK_STATUS_TRANSITION';
    case AssetNotFound = 'ASSET_NOT_FOUND';
    case UnauthorizedAssetAccess = 'UNAUTHORIZED_ASSET_ACCESS';
    case FileNotFound = 'FILE_NOT_FOUND';
    case UnauthorizedFileAccess = 'UNAUTHORIZED_FILE_ACCESS';
    case FileAlreadyAttached = 'FILE_ALREADY_ATTACHED';
    case TaskGroupNotFound = 'TASK_GROUP_NOT_FOUND';
    case UnauthorizedTaskGroupAccess = 'UNAUTHORIZED_TASK_GROUP_ACCESS';
    case NotificationPreferencesNotFound = 'NOTIFICATION_PREFERENCES_NOT_FOUND';
    case AccountNotFound = 'ACCOUNT_NOT_FOUND';
    case UnauthorizedAccountAccess = 'UNAUTHORIZED_ACCOUNT_ACCESS';
    case AccountOwnerCannotBeRemoved = 'ACCOUNT_OWNER_CANNOT_BE_REMOVED';
    case AccountMemberAlreadyExists = 'ACCOUNT_MEMBER_ALREADY_EXISTS';
    case AccountMemberNotFound = 'ACCOUNT_MEMBER_NOT_FOUND';
    case AccountRequired = 'ACCOUNT_REQUIRED';
    case ValidationError = 'VALIDATION_ERROR';
}
