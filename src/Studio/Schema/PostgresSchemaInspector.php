<?php

declare(strict_types=1);

namespace Zara\Studio\Schema;

use Zara\Database\DatabaseInterface;
use Zara\Studio\Quoting\SqlQuoterInterface;
use Zara\Studio\Schema\Dto\ColumnInfo;
use Zara\Studio\Schema\Dto\ForeignKeyInfo;
use Zara\Studio\Schema\Dto\IndexInfo;
use Zara\Studio\Schema\Dto\LogicalType;
use Zara\Studio\Schema\Dto\TableInfo;

/**
 * PostgreSQL introspection: information_schema for columns and foreign keys,
 * pg_catalog for index definitions (information_schema has no index view).
 */
final class PostgresSchemaInspector extends AbstractSchemaInspector
{
    public function __construct(
        private readonly DatabaseInterface $database,
        SqlQuoterInterface $quoter,
    ) {
        parent::__construct($quoter);
    }

    public function dialectKey(): string
    {
        return 'postgres';
    }

    public function listTables(): array
    {
        $rows = $this->database->query(
            "SELECT table_name FROM information_schema.tables
             WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'
             ORDER BY table_name"
        );

        return array_map(static fn(array $row): string => (string) $row['table_name'], $rows);
    }

    public function hasTable(string $table): bool
    {
        return $this->database->fetchColumn(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' AND table_name = ?",
            [$table]
        ) > 0;
    }

    protected function loadTable(string $table): TableInfo
    {
        $relid = $this->database->fetchColumn(
            'SELECT c.oid::bigint FROM pg_class c
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relname = ? AND c.relkind IN (\'r\', \'p\')',
            [$table]
        );

        return new TableInfo(
            $table,
            (string) $this->database->fetchColumn('SELECT current_schema()'),
            $this->loadColumns($table),
            $this->loadIndexes((int) $relid),
            $this->loadForeignKeys((int) $relid),
        );
    }

    /**
     * @return list<ColumnInfo>
     */
    private function loadColumns(string $table): array
    {
        $enumRows = $this->database->query(
            "SELECT attribute.attname, enum.enumlabel
             FROM pg_class AS relation
             JOIN pg_namespace AS namespace ON namespace.oid = relation.relnamespace
             JOIN pg_attribute AS attribute
               ON attribute.attrelid = relation.oid AND attribute.attnum > 0 AND NOT attribute.attisdropped
             JOIN pg_type AS type_row ON type_row.oid = attribute.atttypid
             JOIN pg_enum AS enum ON enum.enumtypid = type_row.oid
             WHERE namespace.nspname = current_schema() AND relation.relname = ?
             ORDER BY attribute.attnum, enum.enumsortorder",
            [$table]
        );
        $declaredValues = [];
        foreach ($enumRows as $enumRow) {
            $declaredValues[(string) $enumRow['attname']][] = (string) $enumRow['enumlabel'];
        }

        $checkRows = $this->database->query(
            "SELECT attribute.attname, constraint_row.conname,
                    pg_get_constraintdef(constraint_row.oid) AS definition
             FROM pg_constraint AS constraint_row
             JOIN pg_class AS relation ON relation.oid = constraint_row.conrelid
             JOIN pg_namespace AS namespace ON namespace.oid = relation.relnamespace
             JOIN unnest(constraint_row.conkey) AS key(attnum) ON TRUE
             JOIN pg_attribute AS attribute
               ON attribute.attrelid = relation.oid AND attribute.attnum = key.attnum
             WHERE namespace.nspname = current_schema()
               AND relation.relname = ? AND constraint_row.contype = 'c'
               AND (left(constraint_row.conname, 10) = 'zara_enum_'
                    OR left(constraint_row.conname, 9) = 'zara_set_')",
            [$table]
        );
        $multipleChoice = [];
        foreach ($checkRows as $checkRow) {
            $definition = (string) $checkRow['definition'];
            $name = (string) $checkRow['attname'];
            if (str_starts_with((string) $checkRow['conname'], 'zara_set_')
                && preg_match("/<@\\s+'((?:''|[^'])*)'::jsonb/i", $definition, $matches) === 1) {
                $decoded = json_decode(str_replace("''", "'", $matches[1]), true);
                if (is_array($decoded) && array_is_list($decoded) && $decoded !== []) {
                    $declaredValues[$name] = $decoded;
                    $multipleChoice[$name] = true;
                }
                continue;
            }
            if (str_starts_with((string) $checkRow['conname'], 'zara_enum_')
                && preg_match_all("/'((?:''|[^'])*)'/", $definition, $labels) > 0) {
                $declaredValues[$name] = array_map(
                    static fn(string $label): string => str_replace("''", "'", $label),
                    $labels[1],
                );
            }
        }

        $rows = $this->database->query(
            "SELECT columns.column_name, columns.data_type, columns.udt_name,
                    columns.is_nullable, columns.column_default,
                    columns.character_maximum_length, columns.numeric_precision, columns.numeric_scale,
                    format_type(attribute.atttypid, attribute.atttypmod) AS formatted_type,
                    pg_type_row.typtype
             FROM information_schema.columns AS columns
             JOIN pg_namespace AS namespace ON namespace.nspname = columns.table_schema
             JOIN pg_class AS relation
               ON relation.relnamespace = namespace.oid AND relation.relname = columns.table_name
             JOIN pg_attribute AS attribute
               ON attribute.attrelid = relation.oid AND attribute.attname = columns.column_name
              AND attribute.attnum > 0 AND NOT attribute.attisdropped
             JOIN pg_type AS pg_type_row ON pg_type_row.oid = attribute.atttypid
             WHERE columns.table_schema = current_schema() AND columns.table_name = ?
             ORDER BY columns.ordinal_position",
            [$table]
        );

        return array_map(
            fn(array $row): ColumnInfo => $this->columnFromRow(
                $row,
                $declaredValues[(string) $row['column_name']] ?? [],
                $multipleChoice[(string) $row['column_name']] ?? false,
            ),
            $rows,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function columnFromRow(array $row, array $declaredValues = [], bool $multipleChoice = false): ColumnInfo
    {
        $dataType = strtolower((string) $row['data_type']);
        $udtName = strtolower((string) $row['udt_name']);
        $default = $row['column_default'] === null ? null : (string) $row['column_default'];

        $autoIncrement = $default !== null
            && (str_starts_with($default, 'nextval(') || str_contains($default, 'generated'));

        $logical = match (true) {
            $row['typtype'] === 'e' || $udtName === 'enum' => LogicalType::String,
            $dataType === 'USER-DEFINED' => LogicalType::String,
            $udtName === 'bool' || $dataType === 'boolean' => LogicalType::Bool,
            $dataType === 'integer' || $udtName === 'int4' => LogicalType::Int,
            $dataType === 'bigint' || $udtName === 'int8' => LogicalType::BigInt,
            $dataType === 'smallint' || $udtName === 'int2' => LogicalType::Int,
            $dataType === 'numeric' => LogicalType::Decimal,
            in_array($dataType, ['real', 'double precision'], true) => LogicalType::Float,
            $dataType === 'text' || $udtName === 'text' => LogicalType::Text,
            str_contains($dataType, 'char') => LogicalType::String,
            $dataType === 'uuid' => LogicalType::String,
            $dataType === 'json' || $dataType === 'jsonb' => LogicalType::Json,
            $dataType === 'date' => LogicalType::Date,
            str_contains($dataType, 'timestamp') => LogicalType::DateTime,
            str_contains($dataType, 'time') => LogicalType::Time,
            $dataType === 'bytea' => LogicalType::Binary,
            str_starts_with($dataType, 'interval') => LogicalType::String,
            default => LogicalType::fromEngine($dataType),
        };

        $length = $this->nullableInt($row['character_maximum_length']);
        $precision = null;
        $scale = null;
        if ($dataType === 'numeric') {
            $precision = $this->nullableInt($row['numeric_precision']);
            $scale = $this->nullableInt($row['numeric_scale']);
        }

        return new ColumnInfo(
            (string) $row['column_name'],
            (string) ($row['formatted_type'] ?? (
                $udtName !== '' && in_array($dataType, ['USER-DEFINED', 'ARRAY'], true)
                    ? $dataType . ':' . $udtName
                    : $dataType
            )),
            $logical,
            $row['is_nullable'] === 'YES',
            $default,
            $autoIncrement,
            false,
            $length,
            $precision,
            $scale,
            $declaredValues,
            $multipleChoice,
            $multipleChoice,
        );
    }

    /**
     * @return list<IndexInfo>
     */
    private function loadIndexes(int $relid): array
    {
        $rows = $this->database->query(
            'SELECT i.relname, ix.indisunique, ix.indisprimary,
                    a.attname, array_position(ix.indkey, a.attnum) AS pos
             FROM pg_index ix
             JOIN pg_class i ON i.oid = ix.indexrelid
             JOIN pg_attribute a ON a.attrelid = ix.indrelid AND a.attnum = ANY(ix.indkey)
             WHERE ix.indrelid = ?::oid
             ORDER BY ix.indexrelid, pos',
            [$relid]
        );

        $names = [];
        $byIndex = [];
        foreach ($rows as $row) {
            $indexName = (string) $row['relname'];
            if (!isset($byIndex[$indexName])) {
                $byIndex[$indexName] = [
                    'unique' => (bool) $row['indisunique'],
                    'primary' => (bool) $row['indisprimary'],
                    'columns' => [],
                ];
                $names[] = $indexName;
            }
            $byIndex[$indexName]['columns'][] = (string) $row['attname'];
        }

        $indexes = [];
        foreach ($names as $indexName) {
            $indexes[] = new IndexInfo(
                $indexName,
                $byIndex[$indexName]['unique'],
                $byIndex[$indexName]['primary'],
                $byIndex[$indexName]['columns'],
            );
        }

        return $indexes;
    }

    /**
     * @return list<ForeignKeyInfo>
     */
    private function loadForeignKeys(int $relid): array
    {
        $rows = $this->database->query(
            "SELECT con.conname,
                    (SELECT string_agg(att.attname, ',' ORDER BY u.forced_offset)
                       FROM unnest(con.conkey) WITH ORDINALITY AS u(attnum, forced_offset)
                       JOIN pg_attribute att ON att.attrelid = con.conrelid AND att.attnum = u.attnum
                    ) AS local_cols,
                    refcls.relname AS foreign_table,
                    (SELECT string_agg(att.attname, ',' ORDER BY u.forced_offset)
                       FROM unnest(con.confkey) WITH ORDINALITY AS u(attnum, forced_offset)
                       JOIN pg_attribute att ON att.attrelid = con.confrelid AND att.attnum = u.attnum
                    ) AS foreign_cols,
                    con.confdeltype, con.confupdtype
             FROM pg_constraint con
             JOIN pg_class refcls ON refcls.oid = con.confrelid
             WHERE con.conrelid = ?::oid AND con.contype = 'f'
             ORDER BY con.conname",
            [$relid]
        );

        $foreignKeys = [];
        foreach ($rows as $row) {
            $foreignKeys[] = new ForeignKeyInfo(
                (string) $row['conname'],
                $row['local_cols'] === null || $row['local_cols'] === '' ? [] : explode(',', (string) $row['local_cols']),
                (string) $row['foreign_table'],
                $row['foreign_cols'] === null || $row['foreign_cols'] === '' ? [] : explode(',', (string) $row['foreign_cols']),
                self::rule((string) $row['confdeltype']),
                self::rule((string) $row['confupdtype']),
            );
        }

        return $foreignKeys;
    }

    private static function rule(string $code): ?string
    {
        return match ($code) {
            'a' => 'NO ACTION',
            'r' => 'RESTRICT',
            'c' => 'CASCADE',
            'n' => 'SET NULL',
            'd' => 'SET DEFAULT',
            default => null,
        };
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
