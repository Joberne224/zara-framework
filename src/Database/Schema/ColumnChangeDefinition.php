<?php
declare(strict_types=1);

namespace Zara\Database\Schema;

final class ColumnChangeDefinition
{
    public function __construct(
        public readonly ColumnDefinition $original,
        public readonly ColumnDefinition $column,
        public readonly bool $preserveDefault = false,
    ) {
    }
}
