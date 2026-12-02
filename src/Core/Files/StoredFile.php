<?php

declare(strict_types=1);

namespace Zara\Core\Files;

final readonly class StoredFile
{
    public function __construct(
        public string $path,
        public int $size,
        public string $mimeType,
        public string $originalName,
        public string $hash,
    ) {
    }
}
