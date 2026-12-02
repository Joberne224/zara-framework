<?php

declare(strict_types=1);

namespace Zara\Studio\Exception;

/**
 * Raised when an identifier cannot be safely escaped for interpolation
 * into SQL text (empty, control bytes, NUL, oversized segment).
 */
final class UnsafeIdentifierException extends StudioException
{
    public static function forName(string $identifier, string $reason): self
    {
        return new self(sprintf(
            'Unsafe SQL identifier "%s": %s.',
            self::safeLabel($identifier),
            $reason
        ));
    }
}
