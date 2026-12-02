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
 * MySQL introspection via information_schema, scoped to the connected
 * database (DATABASE()), never the whole server.
 */
final class MysqlSchemaInspector extends AbstractSchemaInspector
{
    public function __construct(
        private readonly DatabaseInterface $database,
        SqlQuoterInterface $quoter,
    ) {
        parent::__construct($quoter);
    }

    public function dialectKey(): string
    {
        return 'mysql';
    }

    public function listTables(): array
    {
        $rows = $this->database->query(
            'SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\'
             ORDER BY TABLE_NAME'
        );

        return array_map(static fn(array $row): string => (string) $row['TABLE_NAME'], $rows);
    }

    public function hasTable(string $table): bool
    {
        return $this->database->fetchColumn(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\' AND TABLE_NAME = ?',
            [$table]
        ) > 0;
    }

    protected function loadTable(string $table): TableInfo
    {
        $columns = $this->loadColumns($table);

        return new TableInfo(
            $table,
            (string) $this->database->fetchColumn('SELECT DATABASE()'),
            $columns,
            $this->loadIndexes($table, $columns),
            $this->loadForeignKeys($table),
        );
    }

    /**
     * @return list<ColumnInfo>
     */
    private function loadColumns(string $table): array
    {
        $rows = $this->database->query(
            'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT,
                    EXTRA, CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION',
            [$table]
        );

        return array_map([$this, 'columnFromRow'], $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function columnFromRow(array $row): ColumnInfo
    {
        $dataType = strtolower((string) $row['DATA_TYPE']);
        $columnType = (string) $row['COLUMN_TYPE'];
        // An enum's labels are case-sensitive data, so the flags are matched on
        // a lowercased copy while the column keeps the type as the engine spells it.
        $columnTypeLower = strtolower($columnType);
        $extra = strtolower((string) $row['EXTRA']);
        $unsigned = str_contains($columnTypeLower, 'unsigned');

        // Display width in COLUMN_TYPE, e.g. "int(11)" or "decimal(10,2)".
        $displayLength = null;
        if (preg_match('/\((\d+)(?:,\s*(\d+))?\)/', $columnTypeLower, $m) === 1) {
            $displayLength = (int) $m[1];
        }

        $logical = match (true) {
            $dataType === 'tinyint' && $displayLength === 1 => LogicalType::Bool,
            $dataType === 'set' => LogicalType::Json,
            $dataType === 'enum' => LogicalType::String,
            $dataType === 'year' => LogicalType::Int,
            default => LogicalType::fromEngine($dataType),
        };

        $isText = in_array($dataType, ['tinytext', 'text', 'mediumtext', 'longtext'], true);
        $length = null;
        if (in_array($dataType, ['char', 'varchar', 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'], true)) {
            $length = $this->nullableInt($row['CHARACTER_MAXIMUM_LENGTH']);
        }

        $precision = null;
        $scale = null;
        if ($dataType === 'decimal' || $dataType === 'numeric') {
            $precision = $this->nullableInt($row['NUMERIC_PRECISION']);
            $scale = $this->nullableInt($row['NUMERIC_SCALE']);
        }

        return new ColumnInfo(
            (string) $row['COLUMN_NAME'],
            $columnType,
            $logical,
            $row['IS_NULLABLE'] === 'YES',
            $row['COLUMN_DEFAULT'] === null ? null : (string) $row['COLUMN_DEFAULT'],
            str_contains($extra, 'auto_increment'),
            $unsigned,
            $length,
            $precision,
            $scale,
            multipleChoice: $dataType === 'set',
        );
    }

    /**
     * @param list<ColumnInfo> $columns
     * @return list<IndexInfo>
     */
    private function loadIndexes(string $table, array $columns): array
    {
        $rows = $this->database->query(
            'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
             ORDER BY INDEX_NAME, SEQ_IN_INDEX',
            [$table]
        );

        $names = [];
        $byIndex = [];
        foreach ($rows as $row) {
            $indexName = (string) $row['INDEX_NAME'];
            if (!isset($byIndex[$indexName])) {
                $byIndex[$indexName] = ['unique' => (string) $row['NON_UNIQUE'] === '0', 'columns' => []];
                $names[] = $indexName;
            }
            $byIndex[$indexName]['columns'][] = (string) $row['COLUMN_NAME'];
        }

        $indexes = [];
        foreach ($names as $indexName) {
            $indexes[] = new IndexInfo(
                $indexName,
                $byIndex[$indexName]['unique'],
                $indexName === 'PRIMARY',
                $byIndex[$indexName]['columns'],
            );
        }

        return $indexes;
    }

    /**
     * @return list<ForeignKeyInfo>
     */
    private function loadForeignKeys(string $table): array
    {
        $rows = $this->database->query(
            'SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.ORDINAL_POSITION,
                    k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                    r.DELETE_RULE, r.UPDATE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.TABLE_SCHEMA
              AND r.TABLE_NAME = k.TABLE_NAME
              AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ?
               AND k.REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
            [$table]
        );

        $names = [];
        $byFk = [];
        foreach ($rows as $row) {
            $fkName = (string) $row['CONSTRAINT_NAME'];
            if (!isset($byFk[$fkName])) {
                $byFk[$fkName] = [
                    'columns' => [],
                    'referencedTable' => (string) $row['REFERENCED_TABLE_NAME'],
                    'referencedColumns' => [],
                    'onDelete' => $row['DELETE_RULE'] === null ? null : (string) $row['DELETE_RULE'],
                    'onUpdate' => $row['UPDATE_RULE'] === null ? null : (string) $row['UPDATE_RULE'],
                ];
                $names[] = $fkName;
            }
            $byFk[$fkName]['columns'][] = (string) $row['COLUMN_NAME'];
            $byFk[$fkName]['referencedColumns'][] = (string) $row['REFERENCED_COLUMN_NAME'];
        }

        $foreignKeys = [];
        foreach ($names as $fkName) {
            $foreignKeys[] = new ForeignKeyInfo(
                $fkName,
                $byFk[$fkName]['columns'],
                $byFk[$fkName]['referencedTable'],
                $byFk[$fkName]['referencedColumns'],
                $byFk[$fkName]['onDelete'],
                $byFk[$fkName]['onUpdate'],
            );
        }

        return $foreignKeys;
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
