<?php

declare(strict_types=1);

namespace Zara\Config\Exceptions;

use RuntimeException;

/** Thrown when the .env file cannot be read, backed up, or atomically replaced. */
final class EnvWriteException extends RuntimeException
{
}
