<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

/**
 * Represents the result of a console query execution.
 */
final readonly class ConsoleQueryResult
{
    /**
     * @param bool $success Whether the query executed successfully
     * @param string $error Error message if query failed
     * @param list<string> $columns Column names (for SELECT queries)
     * @param list<list<string>> $rows Formatted row data (for SELECT queries)
     * @param int $rowCount Total number of rows returned (for SELECT queries)
     * @param int $affectedRows Number of rows affected (for INSERT/UPDATE/DELETE)
     * @param float $executionTimeMs Execution time in milliseconds
     * @param bool $truncated Whether results were truncated (too many rows)
     * @param bool $inTransaction Whether the query was executed in a transaction
     * @param bool $isWriteQuery Whether the query is a write operation
     */
    public function __construct(
        public bool $success,
        public string $error = '',
        public array $columns = [],
        public array $rows = [],
        public int $rowCount = 0,
        public int $affectedRows = 0,
        public float $executionTimeMs = 0.0,
        public bool $truncated = false,
        public bool $inTransaction = false,
        public bool $isWriteQuery = false,
    ) {
    }

    /**
     * Get a summary string for display.
     */
    public function getSummary(): string
    {
        if (!$this->success) {
            return 'Error: ' . ($this->error !== '' ? $this->error : 'Unknown error');
        }

        $parts = [];

        if ($this->rowCount > 0) {
            $parts[] = sprintf('%d row%s', $this->rowCount, $this->rowCount === 1 ? '' : 's');
        } elseif ($this->affectedRows > 0) {
            $parts[] = sprintf('%d row%s affected', $this->affectedRows, $this->affectedRows === 1 ? '' : 's');
        } else {
            $parts[] = 'OK';
        }

        $parts[] = sprintf('%.2f ms', $this->executionTimeMs);

        return implode(' · ', $parts);
    }

    /**
     * Check if this is a SELECT query result (has columns and rows).
     */
    public function hasResultSet(): bool
    {
        return $this->columns !== [] || $this->rows !== [];
    }

    /**
     * Convert to array for serialization.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'error' => $this->error,
            'columns' => $this->columns,
            'rows' => $this->rows,
            'row_count' => $this->rowCount,
            'affected_rows' => $this->affectedRows,
            'execution_time_ms' => $this->executionTimeMs,
            'truncated' => $this->truncated,
            'in_transaction' => $this->inTransaction,
            'is_write_query' => $this->isWriteQuery,
            'summary' => $this->getSummary(),
        ];
    }

    /**
     * Create from array.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            success: $data['success'] ?? false,
            error: $data['error'] ?? '',
            columns: $data['columns'] ?? [],
            rows: $data['rows'] ?? [],
            rowCount: $data['row_count'] ?? 0,
            affectedRows: $data['affected_rows'] ?? 0,
            executionTimeMs: $data['execution_time_ms'] ?? 0.0,
            truncated: $data['truncated'] ?? false,
            inTransaction: $data['in_transaction'] ?? false,
            isWriteQuery: $data['is_write_query'] ?? false,
        );
    }
}
