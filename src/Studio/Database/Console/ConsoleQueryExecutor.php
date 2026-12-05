<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

use Zara\Database\DatabaseInterface;
use Zara\Database\Exceptions\TransactionException;

/**
 * Executes queries and returns formatted results for the console.
 * Centralizes query execution logic and result formatting.
 */
final class ConsoleQueryExecutor
{
    private const READ_KEYWORDS = [
        'SELECT' => true,
        'SHOW' => true,
        'DESCRIBE' => true,
        'DESC' => true,
        'EXPLAIN' => true,
        'PRAGMA' => true,
        'VALUES' => true,
        'WITH' => true,
        'TABLE' => true,
    ];

    private int $maxDisplayRows;
    private int $maxDisplayCellBytes;

    public function __construct(
        private readonly DatabaseInterface $database,
        int $maxDisplayRows = 200,
        int $maxDisplayCellBytes = 20000,
    ) {
        $this->maxDisplayRows = $maxDisplayRows;
        $this->maxDisplayCellBytes = $maxDisplayCellBytes;
    }

    /**
     * Start a new transaction.
     */
    public function beginTransaction(): bool
    {
        if ($this->database->isInTransaction()) {
            return false; // Already in transaction
        }

        try {
            $this->database->beginTransaction();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Commit the current transaction.
     */
    public function commit(): bool
    {
        if (!$this->database->isInTransaction()) {
            return false; // No transaction to commit
        }

        try {
            $this->database->commit();
            return true;
        } catch (TransactionException) {
            return false;
        }
    }

    /**
     * Rollback the current transaction.
     */
    public function rollback(): bool
    {
        if (!$this->database->isInTransaction()) {
            return false; // No transaction to rollback
        }

        try {
            $this->database->rollback();
            return true;
        } catch (TransactionException) {
            return false;
        }
    }

    /**
     * Check if we're currently in a transaction.
     *
     * The answer comes from the connection itself, not from an executor-side
     * flag: executors are created per request, while the transaction lives on
     * the (persistent) connection, so only the connection holds the truth.
     */
    public function isInTransaction(): bool
    {
        return $this->database->isInTransaction();
    }

    /**
     * Execute a query and return formatted results.
     *
     * @param string $sql The SQL query to execute
     * @return ConsoleQueryResult The execution result
     */
    public function execute(string $sql): ConsoleQueryResult
    {
        $startedAt = hrtime(true);
        $error = '';
        $rowCount = 0;
        $affectedRows = 0;
        $columns = [];
        $rows = [];
        $success = false;
        $keyword = $this->firstKeyword($sql);
        $returnsRows = isset(self::READ_KEYWORDS[$keyword]);
        $isWriteQuery = !$returnsRows;

        try {
            // Check if this is a SELECT query (returns rows)
            if ($returnsRows) {
                $result = $this->database->query($sql);
                $rowCount = count($result);
                $affectedRows = $rowCount;

                // Limit the number of rows displayed
                $displayRows = array_slice($result, 0, $this->maxDisplayRows);

                if ($displayRows !== []) {
                    $columns = array_keys($displayRows[0]);

                    // Format cell values
                    foreach ($displayRows as $row) {
                        $formattedRow = [];
                        foreach ($row as $value) {
                            $formattedRow[] = $this->formatValue($value);
                        }
                        $rows[] = $formattedRow;
                    }
                }

                $success = true;
            } else {
                // Non-SELECT query (INSERT, UPDATE, DELETE, etc.)
                $affectedRows = $this->database->execute($sql);
                $rowCount = 0;
                $success = true;
            }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
            $success = false;
        }

        $executionTimeMs = (hrtime(true) - $startedAt) / 1_000_000;

        return new ConsoleQueryResult(
            success: $success,
            error: $error,
            columns: $columns,
            rows: $rows,
            rowCount: $rowCount,
            affectedRows: $affectedRows,
            executionTimeMs: $executionTimeMs,
            truncated: $rowCount > $this->maxDisplayRows,
            inTransaction: $this->database->isInTransaction(),
            isWriteQuery: $isWriteQuery,
        );
    }

    private function firstKeyword(string $sql): string
    {
        $sql = ltrim($sql);
        while ($sql !== '') {
            if (str_starts_with($sql, '--') || str_starts_with($sql, '#')) {
                $newline = strpos($sql, "\n");
                $sql = $newline === false ? '' : ltrim(substr($sql, $newline + 1));
                continue;
            }
            if (str_starts_with($sql, '/*')) {
                $end = strpos($sql, '*/', 2);
                $sql = $end === false ? '' : ltrim(substr($sql, $end + 2));
                continue;
            }
            break;
        }

        if (preg_match('/\A([A-Za-z_][A-Za-z0-9_]*)/', $sql, $matches) !== 1) {
            return '';
        }

        $keyword = strtoupper($matches[1]);
        if ($keyword !== 'WITH') {
            return $keyword;
        }

        $depth = 0;
        $quote = '';
        $length = strlen($sql);
        for ($i = strlen($matches[0]); $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($quote !== '') {
                if ($char === $quote) {
                    if ($next === $quote) {
                        $i++;
                    } else {
                        $quote = '';
                    }
                } elseif ($quote !== ']' && $char === '\\') {
                    $i++;
                }
                continue;
            }

            if (($char === "'" || $char === '"' || $char === '`' || $char === '[')) {
                $quote = $char === '[' ? ']' : $char;
                continue;
            }
            if (($char === '-' && $next === '-') || $char === '#') {
                $newline = strpos($sql, "\n", $i + ($char === '#' ? 1 : 2));
                $i = $newline === false ? $length : $newline;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
                continue;
            }

            if ($char === '(') {
                $depth++;
                continue;
            }
            if ($char !== ')' || $depth === 0) {
                continue;
            }

            $depth--;
            if ($depth === 0
                && preg_match(
                    '/\G\s*(?:(?:--[^\r\n]*(?:\r\n|\r|\n|$)|\#[^\r\n]*(?:\r\n|\r|\n|$)|\/\*.*?\*\/)\s*)*([A-Za-z_][A-Za-z0-9_]*)/is',
                    $sql,
                    $nextKeyword,
                    0,
                    $i + 1,
                ) === 1
                && in_array(strtoupper($nextKeyword[1]), ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE'], true)
            ) {
                return strtoupper($nextKeyword[1]);
            }
        }

        return 'WITH';
    }

    /**
     * Format a value for display.
     */
    private function formatValue(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            $text = (string) $value;
        } else {
            $text = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[unrenderable value]';
        }

        // Check for binary data
        if (str_contains($text, "\0") || preg_match('//u', $text) !== 1) {
            return sprintf('[binary %d bytes]', strlen($text));
        }

        // Truncate long values
        if (strlen($text) > $this->maxDisplayCellBytes) {
            return substr($text, 0, $this->maxDisplayCellBytes) . ' … [value truncated]';
        }

        return $text;
    }
}
