<?php

declare(strict_types=1);

namespace Zara\Studio\Schema;

use Zara\Studio\Schema\Dto\TableInfo;

/**
 * Read-only introspection of the live database schema. Implementations are
 * per-engine (information_schema for MySQL/PostgreSQL, PRAGMA for SQLite).
 *
 * Deliberately narrow: views and DDL generation (later Studio batches) will
 * extend this contract rather than the DTOs.
 */
interface SchemaInspectorInterface
{
    /**
     * @return list<string> table names, database order
     */
    public function listTables(): array;

    /**
     * @throws \Zara\Studio\Exception\UnknownTableException
     */
    public function inspectTable(string $table): TableInfo;

    public function hasTable(string $table): bool;

    /**
     * Ordered primary key columns; empty when the table has none (or does
     * not exist) — callers wanting the strict error use inspectTable().
     *
     * @return list<string>
     */
    public function primaryKeysOf(string $table): array;

    /** Short engine identifier used in cache keys, e.g. "mysql". */
    public function dialectKey(): string;
}
