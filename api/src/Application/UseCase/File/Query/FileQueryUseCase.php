<?php

declare(strict_types=1);

namespace App\Application\UseCase\File\Query;

use App\Application\Exception\File\FileNotFoundException;
use App\Application\Exception\File\UnauthorizedFileAccessException;
use App\Application\Mapper\File\FileViewModelMapper;
use App\Application\Model\File\Read\FileViewModel;
use App\Application\Policy\File\FileAccessPolicy;
use App\Application\Port\File\FileRepositoryInterface;

final readonly class FileQueryUseCase
{
    public function __construct(
        private FileAccessPolicy $fileAccessPolicy,
        private FileRepositoryInterface $fileRepository,
    ) {
    }

    public function execute(string $userId, string $fileId): FileViewModel
    {
        $file = $this->fileRepository->findById($fileId) ?? throw FileNotFoundException::forResource($fileId);
        if (!$this->fileAccessPolicy->canAccess($file, $userId)) {
            throw UnauthorizedFileAccessException::forUser($file->id, $userId);
        }

        return FileViewModelMapper::fromModel($file);
    }
}
