<?php

declare(strict_types=1);

namespace Zara\Core\Files\Interfaces;

interface UploadOriginCheckerInterface
{
    public function isUploaded(string $tmpPath): bool;
}
