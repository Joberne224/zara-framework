<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

use Zara\Database\DatabaseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;

/**
 * SQLite-specific database console implementation.
 */
final class SQLiteConsole extends AbstractDatabaseConsole
{
    private readonly string $databasePath;

    public function __construct(
        DatabaseInterface $database,
        SessionInterface $session,
        string $databasePath,
        int $maxDisplayRows = 200,
        int $maxDisplayCellBytes = 20000,
    ) {
        parent::__construct($database, $session, $maxDisplayRows, $maxDisplayCellBytes);
        $this->databasePath = $databasePath;
    }

    /**
     * {@inheritdoc}
     */
    public function getDriver(): string
    {
        return 'sqlite';
    }

    /**
     * {@inheritdoc}
     */
    public function getDatabase(): string
    {
        return $this->databasePath;
    }

    /**
     * Get SQLite version.
     */
    public function getVersion(): string
    {
        try {
            $result = $this->getDatabaseConnection()->query('SELECT sqlite_version() as version');
            return $result[0]['version'] ?? 'Unknown';
        } catch (\Throwable) {
            return 'Unknown';
        }
    }

    /**
     * Get SQLite compile-time options.
     *
     * @return list<string>
     */
    public function getCompileOptions(): array
    {
        try {
            $result = $this->getDatabaseConnection()->query("PRAGMA compile_options");
            return array_column($result, 'compile_options');
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get SQLite database information.
     *
     * @return array<string, mixed>
     */
    public function getDatabaseInfo(): array
    {
        try {
            $result = $this->getDatabaseConnection()->query("PRAGMA database_list");
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get list of attached databases.
     *
     * @return list<array<string, mixed>>
     */
    public function getAttachedDatabases(): array
    {
        try {
            $result = $this->getDatabaseConnection()->query("PRAGMA database_list");
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get list of tables.
     *
     * @param string $type Table type filter (table, view, etc.)
     * @return list<string>
     */
    public function getTables(string $type = 'table'): array
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                "SELECT name FROM sqlite_master WHERE type = ? ORDER BY name",
                [$type]
            );
            return array_column($result, 'name');
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get table information.
     *
     * @param string $table Table name
     * @return array<string, mixed>
     */
    public function getTableInfo(string $table): array
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                "SELECT * FROM sqlite_master WHERE type = 'table' AND name = ?",
                [$table]
            );
            return $result[0] ?? [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get table schema (column definitions).
     *
     * @param string $table Table name
     * @return array<string, mixed>
     */
    public function getTableSchema(string $table): array
    {
        try {
            $result = $this->getDatabaseConnection()->query("PRAGMA table_info(`" . $table . "`)");
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Check if a table exists.
     */
    public function tableExists(string $table): bool
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                "SELECT COUNT(*) as count FROM sqlite_master WHERE type = 'table' AND name = ?",
                [$table]
            );
            return ($result[0]['count'] ?? 0) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Get SQLite pragma values.
     *
     * @param string $pragma Pragma name
     * @return mixed
     */
    public function getPragma(string $pragma): mixed
    {
        try {
            $result = $this->getDatabaseConnection()->query("PRAGMA " . $pragma);
            if ($result !== []) {
                return $result[0][strtolower($pragma)] ?? null;
            }
            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Get SQLite foreign key information.
     *
     * @param string $table Table name
     * @return array<string, mixed>
     */
    public function getForeignKeys(string $table): array
    {
        try {
            $result = $this->getDatabaseConnection()->query("PRAGMA foreign_key_list(`" . $table . "`)");
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get SQLite index information.
     *
     * @param string $table Table name
     * @return array<string, mixed>
     */
    public function getIndexes(string $table): array
    {
        try {
            $result = $this->getDatabaseConnection()->query("PRAGMA index_list(`" . $table . "`)");
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get SQLite index details.
     *
     * @param string $index Index name
     * @return array<string, mixed>
     */
    public function getIndexInfo(string $index): array
    {
        try {
            $result = $this->getDatabaseConnection()->query("PRAGMA index_info(`" . $index . "`)");
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get SQLite collations.
     *
     * @return list<array<string, mixed>>
     */
    public function getCollations(): array
    {
        try {
            $result = $this->getDatabaseConnection()->query("PRAGMA collation_list");
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }
}
