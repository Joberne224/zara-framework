<?php

declare(strict_types=1);

namespace Zara\Studio\Exception;

final class UnknownColumnException extends StudioException
{
    public static function forColumn(string $table, string $column): self
    {
        return new self(sprintf(
            'Unknown column "%s" on table "%s".',
            self::safeLabel($column),
            self::safeLabel($table)
        ));
    }
}
