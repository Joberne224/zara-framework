<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

use Zara\Database\DatabaseInterface;

/**
 * Interface for database console implementations.
 * Each database engine (MySQL, PostgreSQL, SQLite) can have its own console
 * with engine-specific features, while sharing common functionality.
 */
interface DatabaseConsoleInterface
{
    /**
     * Get the database driver name.
     */
    public function getDriver(): string;

    /**
     * Get the database name.
     */
    public function getDatabase(): string;

    /**
     * Execute a SQL query.
     *
     * @param string $sql The SQL query to execute
     * @return ConsoleQueryResult The execution result
     */
    public function executeQuery(string $sql): ConsoleQueryResult;

    /**
     * Get the underlying database connection.
     */
    public function getDatabaseConnection(): DatabaseInterface;

    /**
     * Get the console history.
     */
    public function getHistory(): ConsoleHistory;

    /**
     * Get the query executor.
     */
    public function getQueryExecutor(): ConsoleQueryExecutor;

    /**
     * Check if a query is a write operation.
     */
    public function isWriteQuery(string $sql): bool;

    /**
     * Check if a query contains multiple statements.
     */
    public function hasMultipleStatements(string $sql): bool;

    /**
     * Begin a transaction.
     */
    public function beginTransaction(): bool;

    /**
     * Commit a transaction.
     */
    public function commitTransaction(): bool;

    /**
     * Rollback a transaction.
     */
    public function rollbackTransaction(): bool;

    /**
     * Get transaction depth.
     */
    public function getTransactionDepth(): int;
}
