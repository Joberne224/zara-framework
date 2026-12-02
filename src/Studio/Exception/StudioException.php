<?php

declare(strict_types=1);

namespace Zara\Studio\Exception;

use RuntimeException;
use Throwable;

/**
 * Base class for every Studio exception, so callers can catch the whole
 * module with a single type.
 */
class StudioException extends RuntimeException
{
    final public static function safeLabel(string $name): string
    {
        $neutralized = preg_replace('/[\x00-\x1F\x7F]/', '?', $name) ?? '';

        return substr($neutralized, 0, 64);
    }

    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
