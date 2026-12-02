<?php
//File: zara-framework/src/Database/Schema/Grammar/Mysql/ColumnCompiler.php
declare(strict_types=1);

namespace Zara\Database\Schema\Grammar\Mysql;

use Zara\Database\Schema\ColumnDefinition;
use Zara\Database\Schema\ColumnType;

final class ColumnCompiler
{
    public function compile(ColumnDefinition $column): string
    {
        return $this->compileDefinition($column, true);
    }

    public function compileAlter(ColumnDefinition $column): string
    {
        return $this->compileDefinition($column, false);
    }

    private function compileDefinition(ColumnDefinition $column, bool $includeConstraints): string
    {
        $sql = $this->quote($column->name) . ' ' . $this->type($column);

        if ($column->isUnsigned() && in_array($column->type, [ColumnType::Integer, ColumnType::BigInteger], true)) {
            $sql .= ' UNSIGNED';
        }

        $sql .= $column->isNullable() ? ' NULL' : ' NOT NULL';

        if ($column->isAutoIncrement()) {
            if (!in_array($column->type, [ColumnType::Id, ColumnType::Integer, ColumnType::BigInteger], true)) {
                throw new \LogicException(sprintf(
                    'Column "%s": MySQL AUTO_INCREMENT requires an integer column (id/integer/bigInteger).',
                    $column->name
                ));
            }
            $sql .= ' AUTO_INCREMENT';
        }

        if ($includeConstraints && ($column->isPrimary() || $column->isAutoIncrement())) {
            $sql .= ' PRIMARY KEY';
        }

        if ($column->hasDefault()) {
            $sql .= ' DEFAULT ' . $this->formatDefault($column->getDefault());
        }

        if ($includeConstraints && $column->isUnique() && !$column->isAutoIncrement()) {
            $sql .= ' UNIQUE';
        }

        return $sql;
    }

    private function type(ColumnDefinition $column): string
    {
        return match ($column->type) {
            ColumnType::Id => 'BIGINT',
            ColumnType::String => "VARCHAR({$column->length})",
            ColumnType::Text => 'TEXT',
            ColumnType::Integer => 'INT',
            ColumnType::BigInteger => 'BIGINT',
            ColumnType::Boolean => 'TINYINT(1)',
            ColumnType::Decimal => "DECIMAL({$column->precision},{$column->scale})",
            ColumnType::DateTime => 'DATETIME',
            ColumnType::Date => 'DATE',
            ColumnType::Json => 'JSON',
            ColumnType::Enum => 'ENUM(' . $this->formatAllowedValues($column->allowedValues) . ')',
            ColumnType::Set => 'SET(' . $this->formatAllowedValues($column->allowedValues) . ')',
            ColumnType::Binary => "VARBINARY({$column->length})",
            ColumnType::Blob => 'BLOB',
            ColumnType::Geometry => 'GEOMETRY',
            ColumnType::Geography => throw new \LogicException('MySQL does not support the PostGIS geography type.'),
        };
    }

    private function formatDefault(mixed $value): string
    {
        return \Zara\Database\Schema\SchemaDefaultValue::format($value);
    }

    /** @param list<string> $values */
    private function formatAllowedValues(array $values): string
    {
        return implode(', ', array_map(
            static fn(string $value): string => \Zara\Database\Schema\SchemaDefaultValue::format($value),
            $values,
        ));
    }

    private function quote(string $identifier): string
    {
        return '`' . \Zara\Database\Schema\SchemaIdentifier::validate($identifier) . '`';
    }
}
