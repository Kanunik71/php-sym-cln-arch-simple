<?php

declare(strict_types=1);

namespace App\Application\Enum\File;

enum FileUploadStatusEnum: string
{
    case Pending = 'Pending';
    case Confirming = 'Confirming';
    case Completed = 'Completed';
    case Failed = 'Failed';
}
