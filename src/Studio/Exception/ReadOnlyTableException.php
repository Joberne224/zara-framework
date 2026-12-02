<?php

declare(strict_types=1);

namespace Zara\Studio\Exception;

/**
 * Raised on any write attempt against a table without a primary key:
 * no WHERE clause can safely target a single row.
 */
final class ReadOnlyTableException extends StudioException
{
    public static function forTable(string $table): self
    {
        return new self(sprintf(
            'Table "%s" has no primary key and is read-only: a single row cannot be targeted safely.',
            self::safeLabel($table)
        ));
    }
}
