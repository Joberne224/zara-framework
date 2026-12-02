<?php

declare(strict_types=1);

namespace Zara\Core\Files;

use Zara\Core\Files\Interfaces\UploadOriginCheckerInterface;

final class HttpUploadOriginChecker implements UploadOriginCheckerInterface
{
    public function isUploaded(string $tmpPath): bool
    {
        return is_uploaded_file($tmpPath);
    }
}
