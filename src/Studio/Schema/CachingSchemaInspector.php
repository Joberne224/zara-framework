<?php

declare(strict_types=1);

namespace Zara\Studio\Schema;

use Psr\SimpleCache\CacheInterface;
use Zara\Studio\Schema\Dto\TableInfo;

/**
 * Caches per-table schema snapshots so browsing a large database does not
 * re-query information_schema on every request. Schema changes between the
 * TTL and an explicit DDL are picked up via refresh(); the DDL batch will
 * call it after every executed statement.
 */
final class CachingSchemaInspector implements SchemaInspectorInterface
{
    private const TTL_SECONDS = 900;

    public function __construct(
        private readonly SchemaInspectorInterface $inner,
        private readonly CacheInterface $cache,
    ) {
    }

    public function dialectKey(): string
    {
        return $this->inner->dialectKey();
    }

    public function listTables(): array
    {
        $cached = $this->cache->get($this->listKey());

        if (is_array($cached)) {
            return $cached;
        }

        $tables = $this->inner->listTables();
        $this->cache->set($this->listKey(), $tables, self::TTL_SECONDS);

        return $tables;
    }

    public function inspectTable(string $table): TableInfo
    {
        if (!$this->inner->hasTable($table)) {
            // Unknown tables must still raise the inner inspector's error.
            return $this->inner->inspectTable($table);
        }

        $key = $this->tableKey($table);
        $payload = $this->cache->get($key);

        if (is_string($payload)) {
            $decoded = @unserialize($payload, ['allowed_classes' => true]);
            if ($decoded instanceof TableInfo) {
                return $decoded;
            }
        }

        $info = $this->inner->inspectTable($table);
        $this->cache->set($key, serialize($info), self::TTL_SECONDS);

        return $info;
    }

    public function hasTable(string $table): bool
    {
        return in_array($table, $this->listTables(), true);
    }

    public function primaryKeysOf(string $table): array
    {
        return $this->hasTable($table) ? $this->inspectTable($table)->primaryKey : [];
    }

    /** Drops the list entry and every cached table snapshot. */
    public function refresh(): void
    {
        $known = $this->listTables();
        $keys = [$this->listKey()];
        foreach ($known as $table) {
            $keys[] = $this->tableKey($table);
        }

        $this->cache->deleteMultiple($keys);
    }

    /** Clears this Studio-only schema cache without querying the application connection. */
    public function clearCache(): void
    {
        $this->cache->clear();
    }

    /**
     * PSR-16 reserves {}()/\@: and this cache validates its keys strictly,
     * so segments are separated with dots (same convention as EntityCache).
     */
    private function listKey(): string
    {
        return 'studio.schema.' . $this->inner->dialectKey() . '.tables';
    }

    private function tableKey(string $table): string
    {
        return sprintf('studio.schema.%s.table.%s', $this->inner->dialectKey(), hash('xxh128', $table));
    }
}
