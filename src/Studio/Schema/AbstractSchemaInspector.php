<?php

declare(strict_types=1);

namespace Zara\Studio\Schema;

use Zara\Studio\Exception\UnknownTableException;
use Zara\Studio\Quoting\SqlQuoterInterface;
use Zara\Studio\Schema\Dto\TableInfo;

abstract class AbstractSchemaInspector implements SchemaInspectorInterface
{
    public function __construct(
        protected readonly SqlQuoterInterface $quoter,
    ) {
    }

    final public function inspectTable(string $table): TableInfo
    {
        if (!$this->hasTable($table)) {
            throw UnknownTableException::forTable($table);
        }

        return $this->loadTable($table);
    }

    final public function primaryKeysOf(string $table): array
    {
        if (!$this->hasTable($table)) {
            return [];
        }

        return $this->loadTable($table)->primaryKey;
    }

    /** Called only after hasTable() confirmed existence. */
    abstract protected function loadTable(string $table): TableInfo;
}
