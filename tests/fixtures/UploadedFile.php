<?php

declare(strict_types=1);

namespace Symfony\Component\HttpFoundation\File;

/**
 * Minimal test double for the Symfony upload object used by BrandManager.
 */
final class UploadedFile
{
    public function __construct(
        private string $path,
        private readonly string $clientOriginalName,
    ) {
    }

    public function isValid(): bool
    {
        return is_file($this->path) && is_readable($this->path);
    }

    public function getClientOriginalName(): string
    {
        return $this->clientOriginalName;
    }

    public function getSize(): ?int
    {
        $size = @filesize($this->path);

        return is_int($size) ? $size : null;
    }

    public function getPathname(): string
    {
        return $this->path;
    }

    public function move(string $directory, ?string $name = null): self
    {
        $target = rtrim($directory, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . ($name ?? basename($this->path));

        if (!rename($this->path, $target)) {
            throw new \RuntimeException('Unable to move test upload.');
        }

        $this->path = $target;

        return $this;
    }
}
