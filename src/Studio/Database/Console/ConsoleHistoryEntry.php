<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

/**
 * Represents a single query execution entry in the console history.
 */
final readonly class ConsoleHistoryEntry
{
    /**
     * @param string $id Unique identifier for this history entry
     * @param string $query The SQL query that was executed
     * @param string $driver The database driver (mysql, postgres, sqlite)
     * @param string $database The database name
     * @param int $executedAt Unix timestamp when the query was executed
     * @param float $executionTimeMs Execution time in milliseconds
     * @param int $rowCount Number of rows returned (for SELECT queries)
     * @param int $affectedRows Number of rows affected (for INSERT/UPDATE/DELETE)
     * @param bool $success Whether the query executed successfully
     * @param string $errorMessage Error message if the query failed
     */
    public function __construct(
        public string $id,
        public string $query,
        public string $driver,
        public string $database,
        public int $executedAt,
        public float $executionTimeMs,
        public int $rowCount = 0,
        public int $affectedRows = 0,
        public bool $success = true,
        public string $errorMessage = '',
        public ?string $operationType = null,
    ) {
    }

    /**
     * Create a new history entry from query execution data.
     *
     * @param string $query The SQL query
     * @param string $driver The database driver
     * @param string $database The database name
     * @param float $executionTimeMs Execution time in milliseconds
     * @param int $rowCount Number of rows returned
     * @param int $affectedRows Number of rows affected
     * @param bool $success Whether the query succeeded
     * @param string $errorMessage Error message if failed
     * @return self
     */
    public static function create(
        string $query,
        string $driver,
        string $database,
        float $executionTimeMs,
        int $rowCount = 0,
        int $affectedRows = 0,
        bool $success = true,
        string $errorMessage = '',
        ?string $operationType = null,
    ): self {
        return new self(
            id: self::generateId(),
            query: $query,
            driver: $driver,
            database: $database,
            executedAt: time(),
            executionTimeMs: $executionTimeMs,
            rowCount: $rowCount,
            affectedRows: $affectedRows,
            success: $success,
            errorMessage: $errorMessage,
            operationType: $operationType,
        );
    }

    /**
     * Get a human-readable summary of this history entry.
     */
    public function getSummary(): string
    {
        $parts = [];

        if ($this->success) {
            if ($this->rowCount > 0) {
                $parts[] = sprintf('%d row%s', $this->rowCount, $this->rowCount === 1 ? '' : 's');
            } elseif ($this->affectedRows > 0) {
                $parts[] = sprintf('%d row%s affected', $this->affectedRows, $this->affectedRows === 1 ? '' : 's');
            } else {
                $parts[] = 'OK';
            }
        } else {
            $parts[] = 'Error';
        }

        $parts[] = sprintf('%.2f ms', $this->executionTimeMs);

        return implode(' · ', $parts);
    }

    /**
     * Get the formatted execution timestamp.
     */
    public function getFormattedTimestamp(): string
    {
        return date('Y-m-d H:i:s', $this->executedAt);
    }

    /**
     * Get the formatted relative time (e.g., "2 minutes ago").
     */
    public function getRelativeTime(): string
    {
        $diff = time() - $this->executedAt;

        if ($diff < 60) {
            return sprintf('%d second%s ago', $diff, $diff === 1 ? '' : 's');
        }

        $diff = (int) ($diff / 60);
        if ($diff < 60) {
            return sprintf('%d minute%s ago', $diff, $diff === 1 ? '' : 's');
        }

        $diff = (int) ($diff / 60);
        if ($diff < 24) {
            return sprintf('%d hour%s ago', $diff, $diff === 1 ? '' : 's');
        }

        $diff = (int) ($diff / 24);
        if ($diff < 7) {
            return sprintf('%d day%s ago', $diff, $diff === 1 ? '' : 's');
        }

        return $this->getFormattedTimestamp();
    }

    /**
     * Get the type of operation (SELECT, INSERT, UPDATE, DELETE, ...).
     * Derived from the SQL when not explicitly stored.
     */
    public function getOperationType(): string
    {
        if ($this->operationType !== null && $this->operationType !== '') {
            return $this->operationType;
        }

        $sql = ltrim($this->query);
        // Strip leading comments to find the real first keyword.
        $sql = preg_replace('/^(?:\s*(?:--[^\n]*\n|\#.*\n|\/\*[\s\S]*?\*\/|\s+))*/', '', $sql);
        if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)/', $sql, $match) === 1) {
            return strtoupper($match[1]);
        }

        return 'OTHER';
    }

    /**
     * Generate a unique ID for a history entry.
     */
    private static function generateId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Convert to array for serialization.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'query' => $this->query,
            'driver' => $this->driver,
            'database' => $this->database,
            'executed_at' => $this->executedAt,
            'execution_time_ms' => $this->executionTimeMs,
            'row_count' => $this->rowCount,
            'affected_rows' => $this->affectedRows,
            'affectedRows' => $this->affectedRows,
            'success' => $this->success,
            'error_message' => $this->errorMessage,
            'operation_type' => $this->getOperationType(),
        ];
    }

    /**
     * Create a history entry from an array.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'] ?? self::generateId(),
            query: $data['query'] ?? '',
            driver: $data['driver'] ?? '',
            database: $data['database'] ?? '',
            executedAt: $data['executed_at'] ?? time(),
            executionTimeMs: $data['execution_time_ms'] ?? 0.0,
            rowCount: $data['row_count'] ?? 0,
            affectedRows: $data['affected_rows'] ?? 0,
            success: $data['success'] ?? true,
            errorMessage: $data['error_message'] ?? '',
            operationType: $data['operation_type'] ?? null,
        );
    }
}
