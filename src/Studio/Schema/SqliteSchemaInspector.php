<?php

declare(strict_types=1);

namespace Zara\Studio\Schema;

use Zara\Database\DatabaseInterface;
use Zara\Studio\Exception\UnsafeIdentifierException;
use Zara\Studio\Quoting\SqlQuoterInterface;
use Zara\Studio\Schema\Dto\ColumnInfo;
use Zara\Studio\Schema\Dto\ForeignKeyInfo;
use Zara\Studio\Schema\Dto\IndexInfo;
use Zara\Studio\Schema\Dto\LogicalType;
use Zara\Studio\Schema\Dto\TableInfo;

/**
 * SQLite introspection via PRAGMA table_info/index_list/index_info/
 * foreign_key_list. PRAGMA arguments are parsed as identifiers by the
 * engine and cannot be bound as parameters, so table names go through
 * bracket quoting (SQLite's alternative delimited form) after the same
 * safety validation as every other dialect.
 */
final class SqliteSchemaInspector extends AbstractSchemaInspector
{
    public function __construct(
        private readonly DatabaseInterface $database,
        SqlQuoterInterface $quoter,
    ) {
        parent::__construct($quoter);
    }

    public function dialectKey(): string
    {
        return 'sqlite';
    }

    public function listTables(): array
    {
        $rows = $this->database->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        );

        return array_map(static fn(array $row): string => (string) $row['name'], $rows);
    }

    public function hasTable(string $table): bool
    {
        return $this->database->fetchColumn(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$table]
        ) > 0;
    }

    protected function loadTable(string $table): TableInfo
    {
        $quoted = $this->bracketQuote($table);
        $columnRows = $this->database->query(sprintf('PRAGMA table_info(%s)', $quoted));
        $tableSql = (string) $this->database->fetchColumn(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$table],
        );
        $setOptions = [];
        foreach ($this->database->query(
            "SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = ?",
            [$table],
        ) as $trigger) {
            $triggerName = (string) $trigger['name'];
            $triggerSql = (string) $trigger['sql'];
            foreach ($columnRows as $columnRow) {
                $columnName = (string) $columnRow['name'];
                if (str_starts_with($triggerName, 'zara_set_')
                    && str_contains($triggerSql, 'NEW."' . $columnName . '"')) {
                    $setOptions[$columnName] = SqlChoiceParser::fromSetTrigger($triggerSql);
                    break;
                }
            }
        }
        $primaryKeyByOrder = [];
        foreach ($columnRows as $row) {
            $order = (int) ($row['pk'] ?? 0);
            if ($order > 0) {
                $primaryKeyByOrder[$order] = (string) $row['name'];
            }
        }
        ksort($primaryKeyByOrder, SORT_NUMERIC);

        return new TableInfo(
            $table,
            'main',
            $this->loadColumns($columnRows, $tableSql, $setOptions),
            $this->loadIndexes($quoted),
            $this->loadForeignKeys($quoted),
            array_values($primaryKeyByOrder),
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<ColumnInfo>
     */
    private function loadColumns(array $rows, string $tableSql, array $setOptions): array
    {
        $columns = [];
        foreach ($rows as $row) {
            $declared = strtoupper(trim((string) $row['type']));
            $length = null;
            $precision = null;
            $scale = null;
            if (preg_match('/\((\d+)(?:\s*,\s*(\d+))?\)/', $declared, $m) === 1) {
                $scale = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null;
                $length = (int) $m[1];
                if ($scale === null && str_starts_with($declared, 'DEC')) {
                    $precision = $length;
                    $length = null;
                }
            }

            $logical = self::classify($declared);
            $primaryKey = (int) $row['pk'] > 0;
            $name = (string) $row['name'];
            $enumValues = SqlChoiceParser::fromInCheck($tableSql, $name);
            $isSet = array_key_exists($name, $setOptions);

            // INTEGER PRIMARY KEY is an alias for the 64-bit rowid.
            if ($primaryKey && $logical === LogicalType::Int) {
                $logical = LogicalType::BigInt;
            }

            $columns[] = new ColumnInfo(
                $name,
                $declared === '' ? 'blob' : strtolower($declared),
                $logical,
                !((bool) $row['notnull']),
                $row['dflt_value'] === null ? null : (string) $row['dflt_value'],
                false,
                false,
                $length === null || $precision !== null ? null : $length,
                $precision,
                $scale,
                $isSet ? $setOptions[$name] : $enumValues,
                $isSet,
                $isSet,
            );
        }

        return $columns;
    }

    /**
     * @return list<IndexInfo>
     */
    private function loadIndexes(string $quotedTable): array
    {
        $indexes = [];
        foreach ($this->database->query(sprintf('PRAGMA index_list(%s)', $quotedTable)) as $row) {
            $name = (string) $row['name'];
            $columns = [];
            foreach ($this->database->query(sprintf('PRAGMA index_info(%s)', $this->bracketQuote($name))) as $column) {
                if ($column['name'] !== null) {
                    $columns[] = (string) $column['name'];
                }
            }

            $indexes[] = new IndexInfo(
                $name,
                (bool) $row['unique'],
                strtolower((string) ($row['origin'] ?? '')) === 'pk',
                $columns,
            );
        }

        return $indexes;
    }

    /**
     * @return list<ForeignKeyInfo>
     */
    private function loadForeignKeys(string $quotedTable): array
    {
        $byName = [];
        foreach ($this->database->query(sprintf('PRAGMA foreign_key_list(%s)', $quotedTable)) as $row) {
            $name = sprintf('fk_%s_%s', (string) $row['table'], (string) $row['id']);
            $byName[$name] ??= [
                'columns' => [],
                'referencedTable' => (string) $row['table'],
                'referencedColumns' => [],
                'onDelete' => self::normalizeRule($row['on_delete']),
                'onUpdate' => self::normalizeRule($row['on_update']),
            ];
            $byName[$name]['columns'][] = (string) $row['from'];
            $byName[$name]['referencedColumns'][] = $row['to'] === null ? null : (string) $row['to'];
        }

        $foreignKeys = [];
        foreach ($byName as $name => $fk) {
            $foreignKeys[] = new ForeignKeyInfo(
                $name,
                $fk['columns'],
                $fk['referencedTable'],
                array_values(array_filter($fk['referencedColumns'], static fn(?string $c): bool => $c !== null)),
                $fk['onDelete'],
                $fk['onUpdate'],
            );
        }

        return $foreignKeys;
    }

    private static function normalizeRule(mixed $rule): ?string
    {
        $value = $rule === null ? '' : strtoupper((string) $rule);

        return $value === '' ? null : $value;
    }

    /** SQLite has no real type system: classify by declared-type affinity. */
    private static function classify(string $declaredUpper): LogicalType
    {
        $base = preg_replace('/\(\d+(?:,\s*\d+)?\)/', '', $declaredUpper) ?? $declaredUpper;
        $base = trim($base);

        return match (true) {
            str_contains($base, 'INT') => LogicalType::Int,
            str_contains($base, 'CHAR') || str_contains($base, 'CLOB')
                || str_contains($base, 'TEXT') => LogicalType::Text,
            $base === '' || str_contains($base, 'BLOB') => LogicalType::Binary,
            str_contains($base, 'REAL') || str_contains($base, 'FLOA')
                || str_contains($base, 'DOUB') => LogicalType::Float,
            str_contains($base, 'DEC') || str_contains($base, 'NUM') => LogicalType::Decimal,
            str_contains($base, 'BOOL') => LogicalType::Bool,
            str_contains($base, 'DATETIME') || str_contains($base, 'TIMESTAMP') => LogicalType::DateTime,
            str_contains($base, 'DATE') => LogicalType::Date,
            str_contains($base, 'TIME') => LogicalType::Time,
            str_contains($base, 'JSON') => LogicalType::Json,
            default => LogicalType::Unknown,
        };
    }

    private function bracketQuote(string $name): string
    {
        // Validate with the standard quoter first; PRAGMA needs the
        // bracket form, which cannot escape "]", so reject it explicitly.
        $this->quoter->quoteTable($name);

        if (str_contains($name, ']') || str_contains($name, '[')) {
            throw UnsafeIdentifierException::forName($name, 'bracket quoting cannot escape square brackets');
        }

        return '[' . $name . ']';
    }
}
