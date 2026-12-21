<?php

namespace Tests\Support\HTTP;

use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\Files\UploadedFile;

/**
 * UploadedFile test double for CLI PHPUnit tests where PHP's SAPI
 * `is_uploaded_file()` / `move_uploaded_file()` are unavailable.
 * Preserves real finfo MIME type inspection and real file size checks.
 */
final class TestUploadedFile extends UploadedFile
{
    public function isValid(): bool
    {
        return $this->error === UPLOAD_ERR_OK && ! $this->hasMoved && is_file($this->path);
    }

    public function move(string $targetPath, ?string $name = null, bool $overwrite = false): bool
    {
        $targetPath = rtrim($targetPath, '/\\') . DIRECTORY_SEPARATOR;
        if (! is_dir($targetPath)) {
            mkdir($targetPath, 0750, true);
        }

        if ($this->hasMoved) {
            throw HTTPException::forAlreadyMoved();
        }
        if (! $this->isValid()) {
            throw HTTPException::forInvalidFile();
        }

        $name ??= $this->getName();
        $destination = $targetPath . basename($name);

        if (! @rename($this->path, $destination)) {
            if (! @copy($this->path, $destination)) {
                throw HTTPException::forMoveFailed(basename($this->path), $targetPath, 'Failed to move test file');
            }
            @unlink($this->path);
        }

        $this->hasMoved = true;
        $this->path = $targetPath;
        $this->name = basename($destination);

        return true;
    }
}
