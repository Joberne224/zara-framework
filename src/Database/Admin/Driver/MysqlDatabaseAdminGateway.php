<?php

declare(strict_types=1);

namespace Zara\Database\Admin\Driver;

use Zara\Database\MysqlDatabase;
use Zara\Database\Schema\ColumnType;

/** MySQL-specific metadata and cross-schema operations for Database Admin. */
final class MysqlDatabaseAdminGateway
{
    public function __construct(private readonly MysqlDatabase $database)
    {
    }

    /** @return list<string> */
    public function databaseNames(): array
    {
        $names = [];
        foreach ($this->database->query('SHOW DATABASES') as $row) {
            $name = reset($row);
            if (is_string($name) && $name !== '') $names[] = $name;
        }
        return $names;
    }

    /** @return list<array{name: string, default: bool}> */
    public function engines(): array
    {
        $engines = [];
        foreach ($this->database->query('SHOW ENGINES') as $row) {
            $support = $row['Support'] ?? '';
            if (!in_array($support, ['YES', 'DEFAULT'], true)) {
                continue;
            }
            if (!is_string($row['Engine'] ?? null)) {
                continue;
            }
            $engines[] = [
                'name' => $row['Engine'],
                'default' => $support === 'DEFAULT',
            ];
        }

        return $engines;
    }

    /** @return list<array{name: string, charset: string, default: bool}> */
    public function collations(): array
    {
        $collations = [];
        foreach ($this->database->query('SHOW COLLATION') as $row) {
            if (!is_string($row['Collation'] ?? null) || !is_string($row['Charset'] ?? null)) {
                continue;
            }
            $collations[] = [
                'name' => $row['Collation'],
                'charset' => $row['Charset'],
                'default' => ($row['Default'] ?? '') === 'Yes',
            ];
        }

        return $collations;
    }

    /** @return list<array<string, mixed>> */
    public function databaseInventory(): array
    {
        return $this->database->query(
            'SELECT s.SCHEMA_NAME AS database_name,
                    s.DEFAULT_CHARACTER_SET_NAME AS charset_name,
                    s.DEFAULT_COLLATION_NAME AS collation_name,
                    COUNT(t.TABLE_NAME) AS table_count,
                    COALESCE(SUM(COALESCE(t.DATA_LENGTH, 0) + COALESCE(t.INDEX_LENGTH, 0)), 0) AS size_bytes
             FROM information_schema.SCHEMATA s
             LEFT JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = s.SCHEMA_NAME
             WHERE s.SCHEMA_NAME NOT IN (?, ?, ?, ?)
             GROUP BY s.SCHEMA_NAME, s.DEFAULT_CHARACTER_SET_NAME, s.DEFAULT_COLLATION_NAME
             ORDER BY s.SCHEMA_NAME',
            ['information_schema', 'mysql', 'performance_schema', 'sys'],
        );
    }

    /** @return array<string, mixed> */
    public function schema(string $database): array
    {
        return $this->database->fetchOne(
            'SELECT SCHEMA_NAME AS schema_name, DEFAULT_CHARACTER_SET_NAME AS charset_name, '
            . 'DEFAULT_COLLATION_NAME AS collation_name FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$database],
        ) ?? [];
    }

    /** @return list<array<string, mixed>> */
    public function tables(string $database): array
    {
        return $this->database->query(
            'SELECT TABLE_NAME AS table_name, TABLE_TYPE AS table_type, ENGINE AS engine, '
            . 'TABLE_ROWS AS row_estimate, (COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0)) AS size_bytes, '
            . 'CREATE_TIME AS created_at FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            [$database],
        );
    }

    /** @return list<array<string, mixed>> */
    public function columns(string $database, string $table): array
    {
        return $this->database->query(
            'SELECT COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type, IS_NULLABLE AS is_nullable, '
            . 'COLUMN_KEY AS column_key, COLUMN_DEFAULT AS column_default, EXTRA AS extra, '
            . 'COLUMN_COMMENT AS column_comment FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$database, $table],
        );
    }

    public function databaseExists(string $database): bool
    {
        return $this->database->fetchOne(
            'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$database],
        ) !== null;
    }

    public function baseTableExists(string $database, string $table): bool
    {
        return $this->database->fetchOne(
            'SELECT TABLE_NAME FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND TABLE_TYPE = \'BASE TABLE\'',
            [$database, $table],
        ) !== null;
    }

    public function createDatabase(string $name, ?string $collation = null): void
    {
        $collation = $collation === null || $collation === ''
            ? 'utf8mb4_unicode_ci'
            : $collation;
        $collationInfo = null;
        foreach ($this->collations() as $availableCollation) {
            if ($availableCollation['name'] === $collation) {
                $collationInfo = $availableCollation;
                break;
            }
        }
        if ($collationInfo === null) {
            throw new \InvalidArgumentException('Choose a collation supported by the MySQL server.');
        }

        $this->database->execute(
            'CREATE DATABASE ' . $this->quote($name)
            . ' CHARACTER SET ' . $collationInfo['charset']
            . ' COLLATE ' . $collationInfo['name'],
        );
    }

    public function dropDatabase(string $name): void
    {
        $this->database->execute('DROP DATABASE ' . $this->quote($name));
    }

    public function createTableInDatabase(string $database, string $table): void
    {
        $this->database->execute(
            'CREATE TABLE ' . $this->qualified($database, $table) . ' (`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY)',
        );
    }

    public function dropTableInDatabase(string $database, string $table): void
    {
        $this->database->execute('DROP TABLE ' . $this->qualified($database, $table));
    }

    public function addColumnInDatabase(string $database, string $table, string $column, ColumnType $type, int $length): void
    {
        if ($type === ColumnType::String && ($length < 1 || $length > 255)) {
            throw new \InvalidArgumentException('VARCHAR length must be between 1 and 255.');
        }
        $sqlType = match ($type) {
            ColumnType::String => 'VARCHAR(' . $length . ')',
            ColumnType::Text => 'TEXT',
            ColumnType::Integer => 'INT',
            ColumnType::BigInteger => 'BIGINT',
            ColumnType::Decimal => 'DECIMAL(10,2)',
            ColumnType::Boolean => 'TINYINT(1)',
            ColumnType::Date => 'DATE',
            ColumnType::DateTime => 'DATETIME',
            ColumnType::Json => 'JSON',
            default => throw new \InvalidArgumentException('Unsupported column type.'),
        };
        $this->database->execute(
            'ALTER TABLE ' . $this->qualified($database, $table)
            . ' ADD COLUMN ' . $this->quote($column) . ' ' . $sqlType . ' NULL',
        );
    }

    public function dropColumnInDatabase(string $database, string $table, string $column): void
    {
        $this->database->execute(
            'ALTER TABLE ' . $this->qualified($database, $table) . ' DROP COLUMN ' . $this->quote($column),
        );
    }

    private function qualified(string $database, string $table): string
    {
        return $this->quote($database) . '.' . $this->quote($table);
    }

    private function quote(string $identifier): string
    {
        return $this->database->quoteIdentifier($identifier);
    }
}
