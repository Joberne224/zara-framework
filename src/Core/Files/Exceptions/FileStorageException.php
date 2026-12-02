<?php

declare(strict_types=1);

namespace Zara\Core\Files\Exceptions;

use RuntimeException;
use Throwable;

final class FileStorageException extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct('Unable to store the uploaded file.', 0, $previous);
    }
}
