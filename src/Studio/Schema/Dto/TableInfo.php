<?php

declare(strict_types=1);

namespace Zara\Studio\Schema\Dto;

use Zara\Studio\Exception\UnknownColumnException;

/** Immutable snapshot of one table: columns, indexes, foreign keys. */
final class TableInfo
{
    /** @var array<string, ColumnInfo> */
    private array $columnMap;

    /** @var list<string> ordered primary key columns */
    public readonly array $primaryKey;

    /**
     * @param list<ColumnInfo> $columns
     * @param list<IndexInfo> $indexes
     * @param list<ForeignKeyInfo> $foreignKeys
     * @param list<string>|null $primaryKey when null, derived from the primary index
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $schema,
        public readonly array $columns,
        public readonly array $indexes,
        public readonly array $foreignKeys,
        ?array $primaryKey = null,
    ) {
        $this->columnMap = [];
        foreach ($columns as $column) {
            $this->columnMap[$column->name] = $column;
        }

        if ($primaryKey === null) {
            $primaryKey = [];
            foreach ($indexes as $index) {
                if ($index->primary) {
                    $primaryKey = $index->columns;
                    break;
                }
            }
        }

        $this->primaryKey = $primaryKey;
    }

    public function hasColumn(string $name): bool
    {
        return isset($this->columnMap[$name]);
    }

    public function column(string $name): ColumnInfo
    {
        if (!isset($this->columnMap[$name])) {
            throw UnknownColumnException::forColumn($this->name, $name);
        }

        return $this->columnMap[$name];
    }

    /** A table must have a form-round-trippable primary key to be safely writable. */
    public function isEditable(): bool
    {
        if ($this->primaryKey === []) {
            return false;
        }

        foreach ($this->primaryKey as $name) {
            if (!isset($this->columnMap[$name]) || $this->columnMap[$name]->isBinary()) {
                return false;
            }
        }

        return true;
    }
}
