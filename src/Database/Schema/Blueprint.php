<?php
declare(strict_types=1);

namespace Zara\Database\Schema;

/**
 * Collects table intents (columns, indexes, foreign keys) without knowing
 * the final SQL. A SchemaGrammarInterface translates this Blueprint for a
 * given driver. It is used for both Schema::create() (all columns are added)
 * and Schema::table() in an ALTER context (declared columns become ADD COLUMN
 * and dropColumn() marks DROP COLUMN); the Grammar distinguishes these
 * contexts, not the Blueprint itself.
 */
final class Blueprint
{
    /** @var list<ColumnDefinition> */
    private array $columns = [];

    /** @var list<IndexDefinition> */
    private array $indexes = [];

    /** @var list<ForeignKeyDefinition> */
    private array $foreignKeys = [];

    /** @var list<string> */
    private array $droppedColumns = [];

    /** @var list<ColumnChangeDefinition> */
    private array $changedColumns = [];

    /** @var list<string> */
    private array $primaryColumns = [];

    private ?string $engine = null;

    private ?string $collation = null;

    public function __construct(public readonly string $table)
    {
        SchemaIdentifier::validate($table);
    }

    public function engine(string $engine): self
    {
        $this->engine = $engine;

        return $this;
    }

    public function collation(string $collation): self
    {
        $this->collation = $collation;

        return $this;
    }

    /**
     * Auto-incrementing primary key column. Each Grammar maps it to its own
     * mechanism (AUTO_INCREMENT, BIGSERIAL,
     * INTEGER PRIMARY KEY AUTOINCREMENT...).
     */
    public function id(string $name = 'id'): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Id))->primary()->autoIncrement();
    }

    public function string(string $name, int $length = 255): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::String, length: $length));
    }

    public function binary(string $name, int $length = 255): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Binary, length: $length));
    }

    public function blob(string $name): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Blob));
    }

    public function geometry(string $name): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Geometry));
    }

    public function geography(string $name): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Geography));
    }

    public function text(string $name): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Text));
    }

    public function integer(string $name): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Integer));
    }

    public function bigInteger(string $name): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::BigInteger));
    }

    public function boolean(string $name): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Boolean));
    }

    public function decimal(string $name, int $precision = 10, int $scale = 2): ColumnDefinition
    {
        if ($precision < 1 || $scale < 0 || $scale > $precision) {
            throw new \InvalidArgumentException('Decimal precision must be positive and scale must be between zero and precision.');
        }
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Decimal, precision: $precision, scale: $scale));
    }

    public function dateTime(string $name): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::DateTime));
    }

    public function date(string $name): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Date));
    }

    public function json(string $name): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Json));
    }

    /** @param list<string> $values */
    public function enum(string $name, array $values): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Enum, allowedValues: $values));
    }

    /** @param list<string> $values */
    public function set(string $name, array $values): ColumnDefinition
    {
        return $this->addColumn(new ColumnDefinition($name, ColumnType::Set, allowedValues: $values));
    }

    /**
     * @param string|list<string> $columns
     */
    public function index(string|array $columns, ?string $name = null): void
    {
        $columns = (array) $columns;
        $this->indexes[] = new IndexDefinition(SchemaIdentifier::validate($name ?? $this->defaultIndexName($columns, 'index')), $this->validateColumns($columns), unique: false);
    }

    /**
     * @param string|list<string> $columns
     */
    public function uniqueIndex(string|array $columns, ?string $name = null): void
    {
        $columns = (array) $columns;
        $this->indexes[] = new IndexDefinition(SchemaIdentifier::validate($name ?? $this->defaultIndexName($columns, 'unique')), $this->validateColumns($columns), unique: true);
    }

    /**
     * Declares a table-level primary key, including composite keys.
     *
     * @param string|list<string> $columns
     */
    public function primary(string|array $columns): void
    {
        $columns = $this->validateColumns((array) $columns);
        if (count($columns) !== count(array_unique($columns))) {
            throw new \InvalidArgumentException('A primary key cannot include the same column more than once.');
        }
        if ($this->primaryColumns !== []) {
            throw new \InvalidArgumentException('A table can have only one primary key.');
        }

        $this->primaryColumns = $columns;
    }

    public function foreign(
        string $column,
        string $referencedTable,
        string $referencedColumn = 'id',
        string $onDelete = 'RESTRICT',
        string $onUpdate = 'RESTRICT',
    ): void {
        SchemaIdentifier::validate($column);
        SchemaIdentifier::validate($referencedTable);
        SchemaIdentifier::validate($referencedColumn);
        $this->foreignKeys[] = new ForeignKeyDefinition($column, $referencedTable, $referencedColumn, $onDelete, $onUpdate);
    }

    /**
     * Marks an existing column for removal (Schema::table() context only).
     */
    public function dropColumn(string $name): void
    {
        $this->droppedColumns[] = SchemaIdentifier::validate($name);
    }

    public function changeColumn(
        ColumnDefinition $original,
        ColumnDefinition $column,
        bool $preserveDefault = false,
    ): void
    {
        SchemaIdentifier::validate($column->name);
        $this->changedColumns[] = new ColumnChangeDefinition($original, $column, $preserveDefault);
    }

    private function addColumn(ColumnDefinition $column): ColumnDefinition
    {
        SchemaIdentifier::validate($column->name);
        $this->columns[] = $column;

        return $column;
    }

    /** @param list<string> $columns @return list<string> */
    private function validateColumns(array $columns): array
    {
        if ($columns === []) {
            throw new \InvalidArgumentException('An index must include at least one column.');
        }
        return array_map(SchemaIdentifier::validate(...), $columns);
    }

    /**
     * @param list<string> $columns
     */
    private function defaultIndexName(array $columns, string $suffix): string
    {
        return strtolower($this->table . '_' . implode('_', $columns) . '_' . $suffix);
    }

    /** @return list<ColumnDefinition> */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /** @return list<IndexDefinition> */
    public function getIndexes(): array
    {
        return $this->indexes;
    }

    /** @return list<ForeignKeyDefinition> */
    public function getForeignKeys(): array
    {
        return $this->foreignKeys;
    }

    /** @return list<string> */
    public function getDroppedColumns(): array
    {
        return $this->droppedColumns;
    }

    /** @return list<ColumnChangeDefinition> */
    public function getChangedColumns(): array
    {
        return $this->changedColumns;
    }

    /** @return list<string> */
    public function getPrimaryColumns(): array
    {
        return $this->primaryColumns;
    }

    public function getEngine(): ?string
    {
        return $this->engine;
    }

    public function getCollation(): ?string
    {
        return $this->collation;
    }
}
