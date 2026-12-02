<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

use Zara\Database\DatabaseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;

/**
 * PostgreSQL-specific database console implementation.
 */
final class PostgreSQLConsole extends AbstractDatabaseConsole
{
    private readonly string $databaseName;

    public function __construct(
        DatabaseInterface $database,
        SessionInterface $session,
        string $databaseName,
        int $maxDisplayRows = 200,
        int $maxDisplayCellBytes = 20000,
    ) {
        parent::__construct($database, $session, $maxDisplayRows, $maxDisplayCellBytes);
        $this->databaseName = $databaseName;
    }

    /**
     * {@inheritdoc}
     */
    public function getDriver(): string
    {
        return 'postgres';
    }

    /**
     * {@inheritdoc}
     */
    public function getDatabase(): string
    {
        return $this->databaseName;
    }

    /**
     * Get PostgreSQL version.
     */
    public function getVersion(): string
    {
        try {
            $result = $this->getDatabaseConnection()->query('SELECT version() as version');
            return $result[0]['version'] ?? 'Unknown';
        } catch (\Throwable) {
            return 'Unknown';
        }
    }

    /**
     * Get PostgreSQL server parameters.
     *
     * @return array<string, mixed>
     */
    public function getServerParameters(): array
    {
        try {
            $result = $this->getDatabaseConnection()->query('SHOW ALL');
            $params = [];
            foreach ($result as $row) {
                $params[$row['name']] = [
                    'setting' => $row['setting'],
                    'unit' => $row['unit'],
                    'category' => $row['category'],
                    'short_desc' => $row['short_desc'],
                    'extra_desc' => $row['extra_desc'],
                ];
            }
            return $params;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get list of schemas.
     *
     * @return list<string>
     */
    public function getSchemas(): array
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                "SELECT nspname FROM pg_namespace WHERE nspname NOT LIKE 'pg_%' AND nspname != 'information_schema'"
            );
            return array_column($result, 'nspname');
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get list of tables in a schema.
     *
     * @param string $schema Schema name
     * @return list<string>
     */
    public function getTables(string $schema = 'public'): array
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                "SELECT tablename FROM pg_tables WHERE schemaname = ? ORDER BY tablename",
                [$schema]
            );
            return array_column($result, 'tablename');
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get table information.
     *
     * @param string $table Table name
     * @param string $schema Schema name
     * @return array<string, mixed>
     */
    public function getTableInfo(string $table, string $schema = 'public'): array
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                "SELECT * FROM information_schema.tables WHERE table_schema = ? AND table_name = ?",
                [$schema, $table]
            );
            return $result[0] ?? [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get column information for a table.
     *
     * @param string $table Table name
     * @param string $schema Schema name
     * @return array<string, mixed>
     */
    public function getTableColumns(string $table, string $schema = 'public'): array
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                "SELECT * FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position",
                [$schema, $table]
            );
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Check if a table exists.
     */
    public function tableExists(string $table, string $schema = 'public'): bool
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                "SELECT COUNT(*) as count FROM information_schema.tables WHERE table_schema = ? AND table_name = ?",
                [$schema, $table]
            );
            return ($result[0]['count'] ?? 0) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Get PostgreSQL-specific extensions.
     *
     * @return array<string, mixed>
     */
    public function getExtensions(): array
    {
        try {
            $result = $this->getDatabaseConnection()->query('SELECT * FROM pg_available_extensions ORDER BY name');
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get PostgreSQL-specific index information.
     *
     * @param string $table Table name
     * @param string $schema Schema name
     * @return array<string, mixed>
     */
    public function getIndexes(string $table, string $schema = 'public'): array
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                "SELECT * FROM pg_indexes WHERE schemaname = ? AND tablename = ?",
                [$schema, $table]
            );
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }
}
