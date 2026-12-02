<?php
//File: zara-framework/src/Database/Schema/Grammar/Postgres/ColumnCompiler.php

declare(strict_types=1);

namespace Zara\Database\Schema\Grammar\Postgres;

use Zara\Database\Schema\ColumnDefinition;
use Zara\Database\Schema\ColumnType;

final class ColumnCompiler
{
    public function compile(ColumnDefinition $column): string
    {
        $sql = $this->quote($column->name) . ' ' . $this->type($column);

        $sql .= $column->isNullable() ? ' NULL' : ' NOT NULL';

        if ($column->isPrimary() || $column->isAutoIncrement()) {
            // SERIAL/BIGSERIAL already implies NOT NULL and a sequence-backed
            // default. Auto-increment columns remain primary keys for backwards
            // compatibility with id(); Studio can declare an ordinary integer
            // primary key without coupling it to a sequence.
            $sql .= ' PRIMARY KEY';
        }

        if ($column->hasDefault()) {
            $sql .= ' DEFAULT ' . $this->formatDefault($column->getDefault());
        }

        if ($column->isUnique() && !$column->isAutoIncrement()) {
            $sql .= ' UNIQUE';
        }

        // Postgres has no "UNSIGNED" equivalent, so this modifier is silently
        // ignored (see ColumnDefinition::unsigned()).

        if ($column->type === ColumnType::Enum) {
            $sql .= ' CONSTRAINT ' . $this->quote($this->choiceConstraintName($column->name, false))
                . ' CHECK (' . $this->quote($column->name) . ' IN ('
                . $this->formatAllowedValues($column->allowedValues) . '))';
        } elseif ($column->type === ColumnType::Set) {
            $allowed = json_encode($column->allowedValues, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $sql .= ' CONSTRAINT ' . $this->quote($this->choiceConstraintName($column->name, true))
                . ' CHECK (jsonb_typeof(' . $this->quote($column->name) . ") = 'array' AND "
                . $this->quote($column->name) . ' <@ ' . $this->formatDefault($allowed) . '::jsonb)';
        }

        return $sql;
    }

    public function typeForAlter(ColumnDefinition $column): string
    {
        if ($column->isAutoIncrement()) {
            throw new \LogicException('Changing an auto-increment column is not supported by this operation.');
        }

        return $this->type($column);
    }

    private function type(ColumnDefinition $column): string
    {
        if ($column->isAutoIncrement()) {
            return match ($column->type) {
                ColumnType::Id, ColumnType::BigInteger => 'BIGSERIAL',
                ColumnType::Integer => 'SERIAL',
                default => throw new \LogicException(sprintf(
                    'Column "%s": only integer columns (id/integer/bigInteger) can be auto-incrementing on PostgreSQL.',
                    $column->name
                )),
            };
        }

        return match ($column->type) {
            ColumnType::Id => 'BIGSERIAL',
            ColumnType::String => "VARCHAR({$column->length})",
            ColumnType::Text => 'TEXT',
            ColumnType::Integer => 'INTEGER',
            ColumnType::BigInteger => 'BIGINT',
            ColumnType::Boolean => 'BOOLEAN',
            ColumnType::Decimal => "DECIMAL({$column->precision},{$column->scale})",
            ColumnType::DateTime => 'TIMESTAMP',
            ColumnType::Date => 'DATE',
            ColumnType::Json => 'JSONB',
            ColumnType::Enum => 'VARCHAR(255)',
            ColumnType::Set => 'JSONB',
            ColumnType::Binary, ColumnType::Blob => 'BYTEA',
            ColumnType::Geometry => 'geometry',
            ColumnType::Geography => 'geography',
        };
    }

    private function formatDefault(mixed $value): string
    {
        return \Zara\Database\Schema\SchemaDefaultValue::format($value, booleanAsWords: true);
    }

    /** @param list<string> $values */
    private function formatAllowedValues(array $values): string
    {
        return implode(', ', array_map(
            static fn(string $value): string => \Zara\Database\Schema\SchemaDefaultValue::format($value),
            $values,
        ));
    }

    private function choiceConstraintName(string $column, bool $multipleChoice): string
    {
        return 'zara_' . ($multipleChoice ? 'set_' : 'enum_') . substr(hash('sha256', $column), 0, 24);
    }

    private function quote(string $identifier): string
    {
        return '"' . \Zara\Database\Schema\SchemaIdentifier::validate($identifier) . '"';
    }
}
