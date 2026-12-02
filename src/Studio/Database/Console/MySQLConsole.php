<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

use Zara\Database\DatabaseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;

/**
 * MySQL-specific database console implementation.
 */
final class MySQLConsole extends AbstractDatabaseConsole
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
        return 'mysql';
    }

    /**
     * {@inheritdoc}
     */
    public function getDatabase(): string
    {
        return $this->databaseName;
    }

    /**
     * Get MySQL-specific server variables.
     *
     * @return array<string, mixed>
     */
    public function getServerVariables(): array
    {
        try {
            $result = $this->getDatabaseConnection()->query('SHOW VARIABLES');
            $variables = [];
            foreach ($result as $row) {
                $variables[$row['Variable_name']] = $row['Value'];
            }
            return $variables;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get MySQL-specific status variables.
     *
     * @return array<string, mixed>
     */
    public function getStatusVariables(): array
    {
        try {
            $result = $this->getDatabaseConnection()->query('SHOW STATUS');
            $status = [];
            foreach ($result as $row) {
                $status[$row['Variable_name']] = $row['Value'];
            }
            return $status;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get MySQL engine information.
     *
     * @return array<string, mixed>
     */
    public function getEngineInfo(): array
    {
        try {
            $result = $this->getDatabaseConnection()->query('SHOW ENGINES');
            $engines = [];
            foreach ($result as $row) {
                $engines[] = [
                    'name' => $row['Engine'],
                    'support' => $row['Support'],
                    'comment' => $row['Comment'],
                    'transactions' => $row['Transactions'],
                    'xa' => $row['XA'],
                    'savepoints' => $row['Savepoints'],
                ];
            }
            return $engines;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get MySQL version.
     */
    public function getVersion(): string
    {
        try {
            $result = $this->getDatabaseConnection()->query('SELECT VERSION() as version');
            return $result[0]['version'] ?? 'Unknown';
        } catch (\Throwable) {
            return 'Unknown';
        }
    }

    /**
     * Check if a table exists.
     */
    public function tableExists(string $table): bool
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                'SELECT COUNT(*) as count FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
                [$this->databaseName, $table]
            );
            return ($result[0]['count'] ?? 0) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Get table structure.
     *
     * @return array<string, mixed>
     */
    public function getTableStructure(string $table): array
    {
        try {
            $result = $this->getDatabaseConnection()->query('DESCRIBE `' . $this->getDatabaseConnection()->quoteIdentifier($table) . '`');
            return $result;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Get MySQL-specific table information.
     *
     * @return array<string, mixed>
     */
    public function getTableInfo(string $table): array
    {
        try {
            $result = $this->getDatabaseConnection()->query(
                'SELECT * FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
                [$this->databaseName, $table]
            );
            return $result[0] ?? [];
        } catch (\Throwable) {
            return [];
        }
    }
}
