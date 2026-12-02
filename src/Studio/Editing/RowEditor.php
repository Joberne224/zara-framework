<?php

declare(strict_types=1);

namespace Zara\Studio\Editing;

use Zara\Database\DatabaseInterface;
use Zara\Studio\Browsing\StudioSqlBuilder;
use Zara\Studio\Exception\InvalidBrowseRequestException;
use Zara\Studio\Exception\ReadOnlyTableException;
use Zara\Studio\Exception\UnknownTableException;
use Zara\Studio\Schema\CachingSchemaInspector;
use Zara\Studio\Schema\SchemaInspectorInterface;
use Zara\Studio\Schema\Dto\TableInfo;

/**
 * Row writes targeted strictly by the full primary key. Tables without a
 * primary key are refused (ReadOnlyTableException): there is no safe way
 * to address a single row. Values go through StudioSqlBuilder coercion and
 * bound placeholders; the engine's own constraints stay the final arbiter.
 *
 * Concurrency is last-write-wins; the UI says so.
 */
final class RowEditor implements RowEditorInterface
{
    public function __construct(
        private readonly DatabaseInterface $database,
        private readonly SchemaInspectorInterface $inspector,
        private readonly StudioSqlBuilder $builder,
    ) {
    }

    public function create(string $table, array $values): int|string
    {
        $info = $this->editableTable($table);
        $coerced = [];

        foreach ($info->columns as $column) {
            if (!array_key_exists($column->name, $values)) {
                if ($column->autoIncrement || ($column->nullable && $column->defaultValue !== null)) {
                    continue; // let the engine fill it
                }

                if ($column->nullable || $column->defaultValue !== null) {
                    continue;
                }

                throw InvalidBrowseRequestException::create(sprintf('Column "%s" requires a value.', $column->name));
            }

            $raw = $values[$column->name];
            if ($column->autoIncrement && ($raw === null || $raw === '')) {
                continue;
            }

            $coerced[$column->name] = $this->builder->coerceValue($column, $raw, true);
        }

        $statement = $this->builder->compileInsert($info, $coerced);
        $this->database->execute($statement['sql'], $statement['bindings']);
        $this->refreshCache();

        return $this->database->lastInsertId();
    }

    public function update(string $table, array $key, array $values): int
    {
        $info = $this->editableTable($table);

        $set = [];
        foreach ($info->columns as $column) {
            if ($column->autoIncrement || in_array($column->name, $info->primaryKey, true)) {
                continue; // PK and counters are not editable
            }

            if (!array_key_exists($column->name, $values)) {
                continue;
            }

            $set[$column->name] = $this->builder->coerceValue($column, $values[$column->name], true);
        }

        if ($set === []) {
            throw InvalidBrowseRequestException::create('Nothing to update: the form carried no editable column.');
        }

        $statement = $this->builder->compileUpdate($info, $set, $this->keyValues($info, $key));
        $affected = $this->database->execute($statement['sql'], $statement['bindings']);
        $this->refreshCache();

        return $affected;
    }

    public function delete(string $table, array $key): int
    {
        $info = $this->editableTable($table);
        $where = $this->builder->compilePrimaryKeyWhere($info, $this->keyValues($info, $key));

        $affected = $this->database->execute(
            sprintf('DELETE FROM %s %s', $this->builder->tableName($info), $where['sql']),
            $where['bindings']
        );
        $this->refreshCache();

        return $affected;
    }

    private function editableTable(string $table): TableInfo
    {
        if (!$this->inspector->hasTable($table)) {
            throw UnknownTableException::forTable($table);
        }

        $info = $this->inspector->inspectTable($table);
        if (!$info->isEditable()) {
            throw ReadOnlyTableException::forTable($table);
        }

        return $info;
    }

    /**
     * @param array<string, string|null> $key
     * @return array<string, string|int|float|null>
     */
    private function keyValues(TableInfo $info, array $key): array
    {
        foreach (array_keys($key) as $column) {
            if (!is_string($column) || !in_array($column, $info->primaryKey, true)) {
                throw InvalidBrowseRequestException::create(
                    'The row key contains a column that is not part of the primary key.'
                );
            }
        }

        $values = [];
        foreach ($info->primaryKey as $pkName) {
            if (!$info->hasColumn($pkName)) {
                throw InvalidBrowseRequestException::create(sprintf('Primary key column "%s" vanished from the schema.', $pkName));
            }
            if (!array_key_exists($pkName, $key) || $key[$pkName] === null) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'Primary key column "%s" needs a non-null value.',
                    $pkName
                ));
            }

            $values[$pkName] = $this->builder->coerceValue($info->column($pkName), $key[$pkName]);
        }

        return $values;
    }

    private function refreshCache(): void
    {
        if ($this->inspector instanceof CachingSchemaInspector) {
            $this->inspector->refresh();
        }
    }
}
