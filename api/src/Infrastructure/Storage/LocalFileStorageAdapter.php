<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Application\Model\File\Read\StoredObjectModel;
use App\Application\Port\File\FileStorageInterface;
use RuntimeException;

final readonly class LocalFileStorageAdapter implements FileStorageInterface
{
    public function __construct(
        private string $basePath,
    ) {
    }

    public function write(string $storageKey, mixed $contents): void
    {
        $path = $this->resolvePath($storageKey);
        $this->ensureParentDirectory($path);

        if (is_resource($contents)) {
            $target = fopen($path, 'wb');
            if ($target === false) {
                throw new RuntimeException(sprintf('Cannot open file "%s" for writing.', $path));
            }

            stream_copy_to_stream($contents, $target);
            fclose($target);

            return;
        }

        if (!is_string($contents)) {
            throw new RuntimeException('File contents must be a string or stream resource.');
        }

        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException(sprintf('Cannot write file "%s".', $path));
        }
    }

    public function delete(string $storageKey): void
    {
        $path = $this->resolvePath($storageKey);

        if (!is_file($path)) {
            return;
        }

        if (!unlink($path)) {
            throw new RuntimeException(sprintf('Cannot delete file "%s".', $path));
        }
    }

    public function exists(string $storageKey): bool
    {
        return is_file($this->resolvePath($storageKey));
    }

    public function readStream(string $storageKey)
    {
        $path = $this->resolvePath($storageKey);

        if (!is_file($path)) {
            throw new RuntimeException(sprintf('File "%s" does not exist in storage.', $storageKey));
        }

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException(sprintf('Cannot read file "%s".', $path));
        }

        return $stream;
    }

    public function stat(string $storageKey): ?StoredObjectModel
    {
        $path = $this->resolvePath($storageKey);

        if (!is_file($path)) {
            return null;
        }

        $size = filesize($path);
        if ($size === false) {
            throw new RuntimeException(sprintf('Cannot stat file "%s".', $path));
        }

        $mimeType = mime_content_type($path);
        $checksum = hash_file('sha256', $path);
        if ($checksum === false) {
            throw new RuntimeException(sprintf('Cannot hash file "%s".', $path));
        }

        return new StoredObjectModel(
            sizeBytes: $size,
            mimeType: $mimeType !== false ? $mimeType : null,
            checksumSha256: $checksum,
        );
    }

    public function move(string $sourceKey, string $targetKey): void
    {
        if ($sourceKey === $targetKey) {
            return;
        }

        $sourcePath = $this->resolvePath($sourceKey);
        $targetPath = $this->resolvePath($targetKey);
        $sourceExists = is_file($sourcePath);
        $targetExists = is_file($targetPath);

        if (!$sourceExists) {
            if ($targetExists) {
                return;
            }

            throw new RuntimeException(sprintf('File "%s" does not exist in storage.', $sourceKey));
        }

        if ($targetExists) {
            if (!unlink($sourcePath)) {
                throw new RuntimeException(sprintf('Cannot delete file "%s".', $sourcePath));
            }

            return;
        }

        $this->ensureParentDirectory($targetPath);

        if (rename($sourcePath, $targetPath)) {
            return;
        }

        if (!copy($sourcePath, $targetPath)) {
            throw new RuntimeException(sprintf('Cannot move file "%s" to "%s".', $sourcePath, $targetPath));
        }

        if (!unlink($sourcePath)) {
            throw new RuntimeException(sprintf('Cannot delete file "%s".', $sourcePath));
        }
    }

    private function resolvePath(string $storageKey): string
    {
        $normalized = str_replace('\\', '/', $storageKey);
        if ($normalized === '' || str_contains($normalized, '..')) {
            throw new RuntimeException('Invalid storage key.');
        }

        return $this->basePath.'/'.$normalized;
    }

    private function ensureParentDirectory(string $path): void
    {
        $directory = dirname($path);

        if (is_dir($directory)) {
            return;
        }

        if (!mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Cannot create directory "%s".', $directory));
        }
    }
}
