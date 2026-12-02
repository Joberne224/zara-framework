<?php

declare(strict_types=1);

namespace Zara\Core\Files\Exceptions;

use RuntimeException;
use Zara\Core\Files\FileValidationResult;

final class FileValidationException extends RuntimeException
{
    public function __construct(private readonly FileValidationResult $result)
    {
        parent::__construct(implode(' ', $result->getErrors()));
    }

    public function getResult(): FileValidationResult
    {
        return $this->result;
    }
}
