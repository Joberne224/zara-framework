<?php

declare(strict_types=1);

namespace Zara\Studio\Browsing;

use Zara\Database\Query\Internal\ComparisonOperator;
use Zara\Database\Query\Internal\SortDirection;
use Zara\Studio\Exception\InvalidBrowseRequestException;
use Zara\Studio\Exception\UnknownColumnException;
use Zara\Studio\Quoting\MysqlQuoter;
use Zara\Studio\Quoting\SqlQuoterInterface;
use Zara\Studio\Schema\Dto\ColumnInfo;
use Zara\Studio\Schema\Dto\LogicalType;
use Zara\Studio\Schema\Dto\TableInfo;

/**
 * Compiles Studio's own SELECT/INSERT/UPDATE/DELETE text. Values are always
 * bound through "?" placeholders; the only interpolated text is quoted
 * identifiers (quoter) and operators validated against the framework's
 * ComparisonOperator allowlist. Every public method assumes the TableInfo
 * came from the SchemaInspector — that is the column allowlist.
 */
final class StudioSqlBuilder
{
    public function __construct(
        private readonly SqlQuoterInterface $quoter,
    ) {
    }

    /**
     * SELECT expressions per column: binary columns are replaced by their
     * length so raw bytes never leave the database and break page encoding.
     *
     * @return list<array{expression: string, alias: string, column: ColumnInfo}>
     */
    public function projection(TableInfo $table): array
    {
        $projection = [];
        foreach ($table->columns as $column) {
            if ($column->isBinary()) {
                $projection[] = [
                    'expression' => sprintf('LENGTH(%s)', $this->quoter->quoteColumn($column->name)),
                    'alias' => $column->name,
                    'column' => $column,
                ];
                continue;
            }

            $projection[] = [
                'expression' => $this->quoter->quoteColumn($column->name),
                'alias' => $column->name,
                'column' => $column,
            ];
        }

        return $projection;
    }

    /**
     * @param list<Filter> $filters
     * @return array{sql: string, bindings: list<string|int|float|null>}
     */
    public function whereClause(TableInfo $table, array $filters, ?string $search = null): array
    {
        $clauses = [];
        $bindings = [];

        foreach ($filters as $filter) {
            if (!$table->hasColumn($filter->column)) {
                throw UnknownColumnException::forColumn($table->name, $filter->column);
            }

            $column = $table->column($filter->column);
            $quoted = $this->quoter->quoteColumn($column->name);

            if ($filter->operator->isNullCheck()) {
                $clauses[] = sprintf('%s %s', $quoted, $filter->operator === FilterOperator::IsNull ? 'IS NULL' : 'IS NOT NULL');
                continue;
            }

            $raw = trim((string) $filter->value);

            if ($filter->operator === FilterOperator::In) {
                $values = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn(string $v): bool => $v !== ''));
                if ($values === []) {
                    throw InvalidBrowseRequestException::create(sprintf('Operator "in" on column "%s" needs at least one comma-separated value.', $column->name));
                }

                $placeholders = implode(', ', array_fill(0, count($values), '?'));
                $clauses[] = sprintf('%s IN (%s)', $quoted, $placeholders);
                foreach ($values as $value) {
                    $bindings[] = $this->coerce($column, $value);
                }
                continue;
            }

            if ($raw === '' && $column->nullable && $filter->operator === FilterOperator::Equals) {
                // Explicit equals on a nullable column matches NULL too.
                $clauses[] = sprintf('%s IS NULL', $quoted);
                continue;
            }

            if ($raw === '') {
                throw InvalidBrowseRequestException::create(sprintf('Operator "%s" on column "%s" needs a value.', $filter->operator->value, $column->name));
            }

            if ($filter->operator->isLike()) {
                $this->assertTextual($column, $filter->operator);
                $pattern = match ($filter->operator) {
                    FilterOperator::StartsWith => $this->quoter->likeStartsWith($raw),
                    FilterOperator::EndsWith => $this->quoter->likeEndsWith($raw),
                    default => $this->quoter->likeContains($raw),
                };
                $clauses[] = sprintf(
                    '%s %s %s%s',
                    $quoted,
                    ComparisonOperator::validate($filter->operator->sqlOperator()),
                    '?',
                    $this->quoter->likeEscapeClause()
                );
                $bindings[] = $pattern;
                continue;
            }

            $clauses[] = sprintf(
                '%s %s ?',
                $quoted,
                ComparisonOperator::validate($filter->operator->sqlOperator())
            );
            $bindings[] = $this->coerce($column, $raw);
        }

        $search = trim((string) $search);
        if ($search !== '') {
            $searchable = [];
            foreach ($table->columns as $column) {
                if (in_array($column->logicalType, [LogicalType::String, LogicalType::Text, LogicalType::Json, LogicalType::Unknown], true)) {
                    $searchable[] = $column;
                }
            }
            if ($searchable === []) {
                throw InvalidBrowseRequestException::create('This table has no text columns to search.');
            }
            $searchClauses = [];
            $pattern = $this->quoter->likeContains($search);
            foreach ($searchable as $column) {
                $searchClauses[] = sprintf('%s LIKE ?%s', $this->quoter->quoteColumn($column->name), $this->quoter->likeEscapeClause());
                $bindings[] = $pattern;
            }
            $clauses[] = '(' . implode(' OR ', $searchClauses) . ')';
        }

        return [
            'sql' => $clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses),
            'bindings' => $bindings,
        ];
    }

    /**
     * Stable ordering: the requested column first, then every primary key
     * column still missing, so successive pages never see a row twice or
     * miss one when the sort column has duplicates.
     */
    public function orderClause(TableInfo $table, ?string $sortColumn, SortDirection $direction): string
    {
        if ($sortColumn !== null && !$table->hasColumn($sortColumn)) {
            throw UnknownColumnException::forColumn($table->name, $sortColumn);
        }

        $terms = [];
        $used = [];
        if ($sortColumn !== null) {
            // SortDirection is a backed enum: its value is the whole text,
            // never user-built input.
            $terms[] = sprintf('%s %s', $this->quoter->quoteColumn($sortColumn), $direction->value);
            $used[$sortColumn] = true;
        }

        foreach ($table->primaryKey as $pk) {
            if (!isset($used[$pk])) {
                $terms[] = $this->quoter->quoteColumn($pk) . ' ASC';
            }
        }

        return $terms === [] ? '' : 'ORDER BY ' . implode(', ', $terms);
    }

    public function tableName(TableInfo $table): string
    {
        return $this->quoter->quoteTable($table->name);
    }

    /**
     * @param list<string|int|float|null> $bindings
     */
    public function buildSelect(TableInfo $table, int $limit, int $offset, string $whereSql, string $orderSql, array $bindings): string
    {
        $expressions = [];
        foreach ($this->projection($table) as $item) {
            $quoted = $this->quoter->quoteColumn($item['alias']);
            // A computed expression must come back under the column's own
            // name, otherwise the row has no key to render it under.
            $expressions[] = $item['expression'] === $quoted
                ? $quoted
                : sprintf('%s AS %s', $item['expression'], $quoted);
        }

        return sprintf(
            'SELECT %s FROM %s %s %s LIMIT %d OFFSET %d',
            implode(', ', $expressions),
            $this->quoter->quoteTable($table->name),
            $whereSql,
            $orderSql,
            $limit,
            $offset
        );
    }

    public function buildCount(TableInfo $table, string $whereSql): string
    {
        return sprintf(
            'SELECT COUNT(*) AS aggregate FROM %s %s',
            $this->quoter->quoteTable($table->name),
            $whereSql
        );
    }

    /**
     * INSERT of already-coerced values.
     *
     * @param array<string, string|int|float|null> $values column => value
     * @return array{sql: string, bindings: list<string|int|float|null>}
     */
    public function compileInsert(TableInfo $table, array $values): array
    {
        $columns = array_keys($values);
        if ($columns === []) {
            $tableName = $this->quoter->quoteTable($table->name);
            $sql = $this->quoter instanceof MysqlQuoter
                ? sprintf('INSERT INTO %s () VALUES ()', $tableName)
                : sprintf('INSERT INTO %s DEFAULT VALUES', $tableName);

            return ['sql' => $sql, 'bindings' => []];
        }

        $quoted = array_map(fn(string $c): string => $this->assertColumn($table, $c), $columns);
        $placeholders = implode(', ', array_fill(0, count($quoted), '?'));

        return [
            'sql' => sprintf('INSERT INTO %s (%s) VALUES (%s)', $this->quoter->quoteTable($table->name), implode(', ', $quoted), $placeholders),
            'bindings' => array_values($values),
        ];
    }

    /**
     * UPDATE ... SET ... WHERE every primary key column, all bound.
     *
     * @param array<string, string|int|float|null> $values column => new value
     * @param array<string, string|int|float|null> $key    primary key column => value
     * @return array{sql: string, bindings: list<string|int|float|null>}
     */
    public function compileUpdate(TableInfo $table, array $values, array $key): array
    {
        $setParts = [];
        $bindings = [];
        foreach ($values as $column => $value) {
            $setParts[] = sprintf('%s = ?', $this->assertColumn($table, $column));
            $bindings[] = $value;
        }

        $where = $this->compilePrimaryKeyWhere($table, $key);

        return [
            'sql' => sprintf('UPDATE %s SET %s %s', $this->quoter->quoteTable($table->name), implode(', ', $setParts), $where['sql']),
            'bindings' => [...$bindings, ...$where['bindings']],
        ];
    }

    /**
     * @param array<string, string|int|float|null> $key
     * @return array{sql: string, bindings: list<string|int|float|null>}
     */
    public function compilePrimaryKeyWhere(TableInfo $table, array $key): array
    {
        if ($table->primaryKey === []) {
            throw InvalidBrowseRequestException::create(sprintf(
                'Table "%s" has no primary key.',
                $table->name
            ));
        }

        $clauses = [];
        $bindings = [];
        foreach ($table->primaryKey as $pk) {
            if (!array_key_exists($pk, $key)) {
                throw InvalidBrowseRequestException::create(sprintf('Primary key column "%s" is missing from the row key.', $pk));
            }
            if ($key[$pk] === null) {
                throw InvalidBrowseRequestException::create(sprintf('Primary key column "%s" cannot be NULL.', $pk));
            }
            $clauses[] = sprintf('%s = ?', $this->assertColumn($table, $pk));
            $bindings[] = $key[$pk];
        }

        foreach (array_keys($key) as $column) {
            if (!is_string($column) || !in_array($column, $table->primaryKey, true)) {
                throw InvalidBrowseRequestException::create('The row key contains a column that is not part of the primary key.');
            }
        }

        return [
            'sql' => 'WHERE ' . implode(' AND ', $clauses),
            'bindings' => $bindings,
        ];
    }

    private function assertColumn(TableInfo $table, string $column): string
    {
        if (!$table->hasColumn($column)) {
            throw UnknownColumnException::forColumn($table->name, $column);
        }

        return $this->quoter->quoteColumn($column);
    }

    private function assertTextual(ColumnInfo $column, FilterOperator $operator): void
    {
        if (!in_array($column->logicalType, [LogicalType::String, LogicalType::Text, LogicalType::Json, LogicalType::Unknown], true)) {
            throw InvalidBrowseRequestException::create(sprintf(
                'Operator "%s" is only allowed on text columns, and "%s" is %s.',
                $operator->value,
                $column->name,
                $column->typeLabel()
            ));
        }
    }

    /**
     * Strict coercion of one form/filter value for a known column. Nulls
     * are explicit: a NULL is only accepted where the column is nullable
     * (or the value is allowed to be omitted). "1abc" on a numeric column
     * is an error, never a silent PHP cast to 1.
     */
    public function coerceValue(ColumnInfo $column, ?string $value, bool $allowNull = false): string|int|float|null
    {
        if ($column->multipleChoice) {
            return $this->coerceMultipleChoice($column, $value);
        }

        if ($value === null || $value === '') {
            if ($column->isBinary()) {
                if ($allowNull) {
                    return null;
                }
                throw InvalidBrowseRequestException::create(sprintf(
                    'Column "%s" is binary: its content cannot be edited from Studio.',
                    $column->name
                ));
            }

            if ($column->nullable || $allowNull) {
                return null;
            }

            throw InvalidBrowseRequestException::create(sprintf('Column "%s" requires a value.', $column->name));
        }

        if ($column->logicalType === LogicalType::Bool) {
            return match (strtolower($value)) {
                '1', 'true', 'yes', 'on' => 1,
                '0', 'false', 'no', 'off' => 0,
                default => throw InvalidBrowseRequestException::create(sprintf(
                    '"%s" is not a boolean value for column "%s".',
                    substr($value, 0, 32),
                    $column->name
                )),
            };
        }

        $allowedValues = $column->allowedValues();
        if ($allowedValues !== [] && !in_array($value, $allowedValues, true)) {
            throw InvalidBrowseRequestException::create(sprintf(
                'The value for column "%s" must be one of its declared choices.',
                $column->name,
            ));
        }

        if ($column->isNumeric()) {
            if (preg_match('/^-?(0|[1-9]\d*)$/', $value) === 1) {
                if ($column->logicalType === LogicalType::Int) {
                    return (int) $value;
                }

                // Keep BIGINT values as decimal strings; unsigned database
                // BIGINT values can exceed PHP_INT_MAX without losing digits.
                return $value;
            }

            if (
                ($column->logicalType === LogicalType::Decimal || $column->logicalType === LogicalType::Float)
                && preg_match('/^-?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $value) === 1
            ) {
                return $value;
            }

            throw InvalidBrowseRequestException::create(sprintf(
                '"%s" is not a valid value for numeric column "%s" (%s).',
                substr($value, 0, 32),
                $column->name,
                $column->typeLabel()
            ));
        }

        if ($column->length !== null && mb_strlen($value) > $column->length) {
            throw InvalidBrowseRequestException::create(sprintf(
                'Value for column "%s" exceeds its %d-character limit.',
                $column->name,
                $column->length
            ));
        }

        return $value;
    }

    private function coerceMultipleChoice(ColumnInfo $column, ?string $value): string
    {
        if ($value === null || $value === '') {
            $values = [];
        } elseif ($column->multipleChoiceJson) {
            try {
                $values = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'Column "%s" needs a JSON array of selected choices.',
                    $column->name,
                ));
            }
        } else {
            $values = explode(',', $value);
        }

        if (!is_array($values) || !array_is_list($values)) {
            throw InvalidBrowseRequestException::create(sprintf(
                'Column "%s" needs a list of selected choices.',
                $column->name,
            ));
        }

        foreach ($values as $choice) {
            if (!is_string($choice) || !in_array($choice, $column->allowedValues(), true)) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'Column "%s" contains an undeclared choice.',
                    $column->name,
                ));
            }
        }
        if (count(array_unique($values)) !== count($values)) {
            throw InvalidBrowseRequestException::create(sprintf(
                'Column "%s" contains a duplicate choice.',
                $column->name,
            ));
        }

        return $column->multipleChoiceJson
            ? json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            : implode(',', $values);
    }

    /**
     * Filter coercion: an empty equals on a nullable column is turned into
     * IS NULL earlier, so anything reaching here must hold a real value.
     */
    private function coerce(ColumnInfo $column, string $value): string|int|float|null
    {
        if (!$column->isNumeric()) {
            return $value;
        }

        return $this->coerceValue($column, $value);
    }
}
