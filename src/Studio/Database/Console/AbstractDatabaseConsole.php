<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

use Zara\Core\Config\Env;
use Zara\Database\DatabaseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;

/**
 * Abstract base class for database console implementations.
 * Provides common functionality for all database engines.
 */
abstract class AbstractDatabaseConsole implements DatabaseConsoleInterface
{
    protected readonly int $maxDisplayRows;
    protected readonly int $maxDisplayCellBytes;

    public function __construct(
        protected readonly DatabaseInterface $database,
        protected readonly SessionInterface $session,
        int $maxDisplayRows = 200,
        int $maxDisplayCellBytes = 20000,
    ) {
        $this->maxDisplayRows = $maxDisplayRows;
        $this->maxDisplayCellBytes = $maxDisplayCellBytes;
    }

    /**
     * {@inheritdoc}
     */
    public function getDatabaseConnection(): DatabaseInterface
    {
        return $this->database;
    }

    /**
     * {@inheritdoc}
     */
    public function getHistory(): ConsoleHistory
    {
        $maxEntries = (int) (Env::raw('STUDIO_MAX_HISTORY_ENTRIES') ?? ConsoleHistory::DEFAULT_MAX_ENTRIES);
        if ($maxEntries < 1) {
            $maxEntries = ConsoleHistory::DEFAULT_MAX_ENTRIES;
        }

        return new ConsoleHistory($this->session, $maxEntries);
    }

    /**
     * {@inheritdoc}
     */
    public function getQueryExecutor(): ConsoleQueryExecutor
    {
        return new ConsoleQueryExecutor(
            $this->database,
            $this->maxDisplayRows,
            $this->maxDisplayCellBytes,
        );
    }

    /**
     * {@inheritdoc}
     */
    public function executeQuery(string $sql): ConsoleQueryResult
    {
        return $this->getQueryExecutor()->execute($sql);
    }

    /**
     * {@inheritdoc}
     */
    public function beginTransaction(): bool
    {
        try {
            $this->database->beginTransaction();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function commitTransaction(): bool
    {
        try {
            $this->database->commit();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function rollbackTransaction(): bool
    {
        try {
            $this->database->rollback();
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getTransactionDepth(): int
    {
        try {
            $info = $this->database->getProfilerInfo();
            return $info['transaction_depth'] ?? 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Check if a query is a write operation.
     *
     * @param string $sql The SQL query
     */
    public function isWriteQuery(string $sql): bool
    {
        // Remove comments and leading whitespace
        $sql = preg_replace('/^(\s*--[^\n]*\n\s*)*/', '', $sql);
        $sql = preg_replace('/^(\s*#.*\n\s*)*/', '', $sql);
        $sql = preg_replace('/^(\s*\/\*.*?\*\/\s*)*/s', '', $sql);

        if (preg_match('/^\s*(\w+)/i', $sql, $matches)) {
            $keyword = strtoupper($matches[1]);

            // Read-only keywords
            $readKeywords = [
                'SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN',
                'PRAGMA', 'VALUES', 'WITH', 'TABLE',
            ];

            if (in_array($keyword, $readKeywords, true)) {
                // SELECT INTO is a write operation
                if ($keyword === 'SELECT' && preg_match('/\bINTO\b/i', $sql) === 1) {
                    return true;
                }
                return false;
            }

            // All other keywords are considered write operations
            return true;
        }

        // Default to true for safety
        return true;
    }

    /**
     * Check if a query contains multiple statements.
     *
     * @param string $sql The SQL query
     */
    public function hasMultipleStatements(string $sql): bool
    {
        return $this->containsMultipleStatements($sql, $this->getDriver());
    }

    /**
     * Check if SQL contains multiple statements.
     * This is extracted from StudioQueryController for reuse.
     */
    protected function containsMultipleStatements(string $sql, string $driver): bool
    {
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            // Skip line comments
            if ($this->startsLineComment($sql, $i, $driver)) {
                $newline = strpos($sql, "\n", $i + 2);
                $i = $newline === false ? $length : $newline;
                continue;
            }

            // Skip MySQL hash comments
            if ($driver === 'mysql' && $char === '#') {
                $newline = strpos($sql, "\n", $i + 1);
                $i = $newline === false ? $length : $newline;
                continue;
            }

            // Skip block comments
            if ($char === '/' && $next === '*') {
                $i = $this->skipBlockComment($sql, $i);
                continue;
            }

            // Skip PostgreSQL dollar quotes
            if ($driver === 'postgres' && $char === '$'
                && preg_match('/\G\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $tag, 0, $i) === 1) {
                $tagEnd = strpos($sql, $tag[0], $i + strlen($tag[0]));
                $i = $tagEnd === false ? $length : $tagEnd + strlen($tag[0]) - 1;
                continue;
            }

            // Skip quoted values
            if ($char === "'" || $char === '"' || $char === '`' || $char === '[') {
                $backslashEscapes = $driver === 'mysql'
                    || ($driver === 'postgres' && $char === "'" && $this->isPostgresEscapeString($sql, $i));
                $i = $this->skipQuotedValue($sql, $i, $char, $backslashEscapes);
                continue;
            }

            // Check for statement terminator
            if ($char === ';') {
                return $this->hasSqlAfterTerminator($sql, $i + 1, $driver);
            }
        }

        return false;
    }

    /**
     * Check if a position starts a line comment.
     */
    protected function startsLineComment(string $sql, int $position, string $driver): bool
    {
        if (substr($sql, $position, 2) !== '--') {
            return false;
        }

        if ($driver !== 'mysql') {
            return true;
        }

        $next = $sql[$position + 2] ?? '';

        return $next === '' || ord($next) <= 32 || ord($next) === 127;
    }

    /**
     * Check if a quote is part of a PostgreSQL escape string.
     */
    protected function isPostgresEscapeString(string $sql, int $quotePosition): bool
    {
        if ($quotePosition === 0 || strtolower($sql[$quotePosition - 1]) !== 'e') {
            return false;
        }

        $beforePrefix = $sql[$quotePosition - 2] ?? '';

        return $beforePrefix === '' || preg_match('/[A-Za-z0-9_]/', $beforePrefix) !== 1;
    }

    /**
     * Skip a quoted value in SQL.
     */
    protected function skipQuotedValue(string $sql, int $start, string $opening, bool $backslashEscapes): int
    {
        $closing = $opening === '[' ? ']' : $opening;
        $length = strlen($sql);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($backslashEscapes && $sql[$i] === '\\') {
                $i++;
                continue;
            }
            if ($sql[$i] !== $closing) {
                continue;
            }
            if (($sql[$i + 1] ?? '') === $closing) {
                $i++;
                continue;
            }

            return $i;
        }

        return $length;
    }

    /**
     * Skip a block comment in SQL.
     */
    protected function skipBlockComment(string $sql, int $start): int
    {
        $length = strlen($sql);
        $depth = 1;

        for ($i = $start + 2; $i < $length - 1; $i++) {
            if ($sql[$i] === '/' && $sql[$i + 1] === '*') {
                $depth++;
                $i++;
            } elseif ($sql[$i] === '*' && $sql[$i + 1] === '/') {
                $depth--;
                $i++;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return $length;
    }

    /**
     * Check if there is SQL after a statement terminator.
     */
    protected function hasSqlAfterTerminator(string $sql, int $position, string $driver): bool
    {
        $length = strlen($sql);

        for ($i = $position; $i < $length; $i++) {
            if (ctype_space($sql[$i])) {
                continue;
            }
            if ($this->startsLineComment($sql, $i, $driver)) {
                $newline = strpos($sql, "\n", $i + 2);
                $i = $newline === false ? $length : $newline;
                continue;
            }
            if ($driver === 'mysql' && $sql[$i] === '#') {
                $newline = strpos($sql, "\n", $i + 1);
                $i = $newline === false ? $length : $newline;
                continue;
            }
            if ($sql[$i] === '/' && ($sql[$i + 1] ?? '') === '*') {
                $i = $this->skipBlockComment($sql, $i);
                continue;
            }

            return true;
        }

        return false;
    }
}
