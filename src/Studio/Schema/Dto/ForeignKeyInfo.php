<?php

declare(strict_types=1);

namespace Zara\Studio\Schema\Dto;

/** Immutable description of one foreign key constraint. */
final class ForeignKeyInfo
{
    /**
     * @param list<string> $columns
     * @param list<string> $referencedColumns
     */
    public function __construct(
        public readonly string $name,
        public readonly array $columns,
        public readonly string $referencedTable,
        public readonly array $referencedColumns,
        public readonly ?string $onDelete,
        public readonly ?string $onUpdate,
    ) {
    }
}
