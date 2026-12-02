<?php

declare(strict_types=1);

namespace Zara\Config\Exceptions;

use InvalidArgumentException;

/** Thrown when a key is outside the framework's allowlist or has an invalid name. */
final class InvalidEnvKeyException extends InvalidArgumentException
{
}
