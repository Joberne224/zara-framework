<?php

declare(strict_types=1);

namespace Zara\Core\Media;

use InvalidArgumentException;
use Zara\Core\Storage\DiskInterface;

final readonly class MediaStorageConfig
{
    private string $publicRoot;

    public function __construct(
        public string $directory,
        string $publicRoot,
        public int $maxFileSize = 5242880,
        public int $maxImagePixels = 16000000,
        public bool $allowSvg = false,
        public bool $createThumbnails = true,
    ) {
        $segments = explode('/', str_replace('\\', '/', $directory));
        if (
            $directory === ''
            || str_starts_with($directory, '/')
            || str_contains($directory, "\0")
            || in_array('..', $segments, true)
            || in_array('.', $segments, true)
            || $maxFileSize < 1
            || $maxImagePixels < 1
        ) {
            throw new InvalidArgumentException('Media storage configuration is invalid.');
        }

        $resolvedPublicRoot = realpath($publicRoot);
        if ($resolvedPublicRoot === false || !is_dir($resolvedPublicRoot)) {
            throw new InvalidArgumentException('The configured public root must exist.');
        }

        $this->publicRoot = rtrim($resolvedPublicRoot, DIRECTORY_SEPARATOR);
    }

    public function assertPrivate(DiskInterface $disk): void
    {
        $mediaPath = $disk->path($this->directory);
        $publicPrefix = $this->publicRoot . DIRECTORY_SEPARATOR;

        if ($mediaPath === $this->publicRoot || str_starts_with($mediaPath, $publicPrefix)) {
            throw new InvalidArgumentException('Media storage must resolve outside the public web root.');
        }
    }
}
