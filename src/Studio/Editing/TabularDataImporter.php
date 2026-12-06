<?php

declare(strict_types=1);

namespace Zara\Studio\Editing;

use JsonException;
use Zara\Database\DatabaseInterface;
use Zara\Studio\Exception\InvalidBrowseRequestException;
use Zara\Studio\Exception\ReadOnlyTableException;
use Zara\Studio\Exception\UnknownTableException;
use Zara\Studio\Performance\ImportPerformanceTracker;
use Zara\Studio\Schema\Dto\TableInfo;
use Zara\Studio\Schema\SchemaInspectorInterface;

final class TabularDataImporter
{
    public const MAX_FILE_BYTES = 1_048_576;
    public const MAX_ROWS = 500;
    public const PREVIEW_ROWS = 8;

    public function __construct(
        private readonly DatabaseInterface $database,
        private readonly SchemaInspectorInterface $inspector,
        private readonly RowEditorInterface $editor,
    ) {
    }

    /**
     * @return array{columns: list<string>, rows: list<array<string, string|null>>, format: string, bytes: int, notices: list<string>}
     */
    public function preview(string $table, string $format, string $contents): array
    {
        $info = $this->editableTable($table);
        $this->assertFileSize($contents);
        $this->rejectRawSql($contents);
        $format = $this->detectFormat($contents, $format);
        $parsed = match ($format) {
            'csv' => $this->parseCsv($contents),
            'tsv' => $this->parseDelimited($contents, "\t"),
            'json' => $this->parseJson($contents),
            'jsonl', 'ndjson' => $this->parseJsonLines($contents),
            default => throw InvalidBrowseRequestException::create('Choose CSV, TSV, JSON, or JSON Lines as the import format.'),
        };

        $rows = $this->normalizeRows($info, $parsed['columns'], $parsed['rows']);
        $provided = array_fill_keys($parsed['columns'], true);
        $omitted = array_values(array_filter($info->columns, static fn ($column): bool =>
            !isset($provided[$column->name]) && ($column->nullable || $column->autoIncrement || $column->defaultValue !== null)
        ));

        $notices = $omitted === [] ? [] : [sprintf(
            'Omitted %d optional target column(s); database defaults will be used.',
            count($omitted),
        )];
        foreach ($info->primaryKey as $primaryKey) {
            $column = $info->column($primaryKey);
            if (in_array($primaryKey, $parsed['columns'], true)
                || ($column->autoIncrement && count($info->primaryKey) === 1)) {
                continue;
            }
            $notices[] = sprintf('Undo will be unavailable because generated primary key "%s" cannot be captured.', $primaryKey);
            break;
        }

        return [
            'columns' => $parsed['columns'],
            'rows' => $rows,
            'format' => $format === 'ndjson' ? 'jsonl' : $format,
            'bytes' => strlen($contents),
            'notices' => $notices,
        ];
    }

    private function rejectRawSql(string $contents): void
    {
        $withoutComments = preg_replace(
            '/\A(?:\s|--[^\r\n]*(?:\R|\z)|#[^\r\n]*(?:\R|\z)|\/\*[\s\S]*?\*\/)+/',
            '',
            $contents,
        ) ?? $contents;

        if (preg_match('/\A\s*(?:INSERT|UPDATE|DELETE|REPLACE|SELECT|WITH|CREATE|ALTER|DROP|TRUNCATE|GRANT|REVOKE|BEGIN|COMMIT|ROLLBACK|VACUUM|PRAGMA|SET|USE|SHOW|DESCRIBE|EXPLAIN|CALL|EXEC|EXECUTE|START|SAVEPOINT|LOCK|UNLOCK|ANALYZE|DELIMITER|SOURCE)(?=\s|;)/i', $withoutComments) === 1) {
            throw InvalidBrowseRequestException::create(
                'This looks like a raw SQL script. Select SQL script as the import format to review it through the guarded SQL import flow.'
            );
        }
    }

    public function detectFormat(string $contents, string $hint = 'auto'): string
    {
        $hint = strtolower(trim($hint));
        if (in_array($hint, ['csv', 'tsv', 'json', 'jsonl', 'ndjson'], true)) {
            return $hint;
        }
        $trimmed = ltrim($contents, "\xEF\xBB\xBF \t\r\n");
        if ($trimmed !== '' && ($trimmed[0] === '[' || $trimmed[0] === '{')) {
            try {
                json_decode($trimmed, true, 64, JSON_THROW_ON_ERROR);
                return 'json';
            } catch (JsonException) {
                $lines = preg_split('/\R/', trim($trimmed)) ?: [];
                if (count($lines) > 1) {
                    foreach ($lines as $line) {
                        try {
                            $item = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
                            if (!is_array($item) || array_is_list($item)) {
                                return 'csv';
                            }
                        } catch (JsonException) {
                            return str_contains($contents, "\t") && !str_contains($contents, ',') ? 'tsv' : 'csv';
                        }
                    }
                    return 'jsonl';
                }
            }
        }
        return str_contains($contents, "\t") && !str_contains($contents, ',') ? 'tsv' : 'csv';
    }

    /**
     * @param array<mixed> $rows
     */
    public function import(string $table, array $rows): int
    {
        return $this->importTracked($table, $rows)['count'];
    }

    /**
     * Insert rows atomically and capture primary keys plus fingerprints for a
     * later safe undo. The caller enables row locks for MySQL/PostgreSQL.
     *
     * When $performance is supplied, real measurements (monotone durations,
     * memory, transaction outcome) are recorded on it; behaviour is identical
     * either way.
     *
     * @param array<mixed> $rows
     * @return array{count:int,tracked:list<array{key:array<string,string>,fingerprint:string}>}
     */
    public function importTracked(string $table, array $rows, bool $lockRows = true, ?ImportPerformanceTracker $performance = null): array
    {
        $performance ??= new ImportPerformanceTracker();
        $info = $this->editableTable($table);
        if (count($rows) < 1 || count($rows) > self::MAX_ROWS) {
            throw InvalidBrowseRequestException::create(sprintf(
                'An import must contain between 1 and %d rows.',
                self::MAX_ROWS
            ));
        }

        $columns = [];
        foreach ($rows as $row) {
            if (!is_array($row) || $row === array_values($row)) {
                throw InvalidBrowseRequestException::create('The import preview is invalid. Upload the file again.');
            }
            foreach ($row as $column => $value) {
                if (!is_string($column) || !is_string($value) && $value !== null) {
                    throw InvalidBrowseRequestException::create('The import preview contains an invalid cell. Upload the file again.');
                }
                $columns[$column] = true;
            }
        }

        $normalized = $performance->step(
            'normalize rows',
            fn (): array => $this->normalizeRows($info, array_keys($columns), $rows),
        );
        $performance->rows(count($rows), null);

        $result = $performance->transaction(
            'Single transaction (atomic all-or-nothing)',
            1,
            fn (): array => $this->database->transaction(function () use ($info, $normalized, $lockRows): array {
                $tracked = [];
                $canTrack = true;
                foreach ($normalized as $row) {
                    $insertId = $this->editor->create($info->name, $row);
                    $key = [];
                    foreach ($info->primaryKey as $columnName) {
                        $column = $info->column($columnName);
                        if (array_key_exists($columnName, $row) && $row[$columnName] !== null) {
                            $key[$columnName] = $row[$columnName];
                        } elseif ($column->autoIncrement && count($info->primaryKey) === 1) {
                            $key[$columnName] = (string) $insertId;
                        } else {
                            $canTrack = false;
                            break;
                        }
                    }
                    if (!$canTrack) {
                        continue;
                    }
                    $snapshot = $this->findByPrimaryKey($info, $key, $lockRows);
                    if ($snapshot === null) {
                        $canTrack = false;
                        continue;
                    }
                    $tracked[] = ['key' => $key, 'fingerprint' => hash('sha256', serialize($snapshot))];
                }

                return ['count' => count($normalized), 'tracked' => $canTrack ? $tracked : []];
            }),
        );
        $performance->rows(count($rows), $result['count']);

        return $result;
    }

    /**
     * Delete only rows that still exactly match the post-import snapshot.
     * If any row changed, the whole undo is rejected without deleting rows.
     *
     * @param array<mixed> $trackedRows
     * @return array{deleted:int,missing:int}
     */
    public function undo(string $table, array $trackedRows, bool $lockRows = true): array
    {
        $info = $this->editableTable($table);
        if ($trackedRows === [] || count($trackedRows) > self::MAX_ROWS) {
            throw InvalidBrowseRequestException::create('This import has no valid undo record.');
        }

        return $this->database->transaction(function () use ($info, $trackedRows, $lockRows): array {
            $deleted = 0;
            $missing = 0;
            foreach ($trackedRows as $entry) {
                if (!is_array($entry)
                    || !is_array($entry['key'] ?? null)
                    || !is_string($entry['fingerprint'] ?? null)
                    || preg_match('/^[a-f0-9]{64}$/D', $entry['fingerprint']) !== 1) {
                    throw InvalidBrowseRequestException::create('The import undo record is invalid.');
                }
                $key = [];
                foreach ($info->primaryKey as $columnName) {
                    $value = $entry['key'][$columnName] ?? null;
                    if (!is_string($value) || $value === '') {
                        throw InvalidBrowseRequestException::create('The import undo record has an invalid primary key.');
                    }
                    $key[$columnName] = $value;
                }

                $snapshot = $this->findByPrimaryKey($info, $key, $lockRows);
                if ($snapshot === null) {
                    $missing++;
                    continue;
                }
                if (!hash_equals($entry['fingerprint'], hash('sha256', serialize($snapshot)))) {
                    throw InvalidBrowseRequestException::create(
                        'At least one imported row has changed since import. No rows were deleted; undo was cancelled.'
                    );
                }
                $deleted += $this->deleteByPrimaryKey($info, $key);
            }

            return ['deleted' => $deleted, 'missing' => $missing];
        });
    }

    /** @param array<string, string> $key @return array<string, mixed>|null */
    private function findByPrimaryKey(TableInfo $info, array $key, bool $lock): ?array
    {
        $table = $this->qualifiedTableName($info);
        [$where, $bindings] = $this->primaryKeyWhere($info, $key);
        $sql = sprintf('SELECT * FROM %s WHERE %s', $table, $where);
        if ($lock) {
            $sql .= ' FOR UPDATE';
        }

        return $this->database->fetchOne($sql, $bindings);
    }

    /** @param array<string, string> $key */
    private function deleteByPrimaryKey(TableInfo $info, array $key): int
    {
        [$where, $bindings] = $this->primaryKeyWhere($info, $key);

        return $this->database->execute(
            sprintf('DELETE FROM %s WHERE %s', $this->qualifiedTableName($info), $where),
            $bindings,
        );
    }

    private function qualifiedTableName(TableInfo $info): string
    {
        return $info->schema !== null
            ? $this->database->quoteIdentifier($info->schema) . '.' . $this->database->quoteIdentifier($info->name)
            : $this->database->quoteIdentifier($info->name);
    }

    /** @param array<string, string> $key @return array{string,list<string>} */
    private function primaryKeyWhere(TableInfo $info, array $key): array
    {
        $clauses = [];
        $bindings = [];
        foreach ($info->primaryKey as $columnName) {
            if (!array_key_exists($columnName, $key)) {
                throw InvalidBrowseRequestException::create(sprintf('Primary key column "%s" is missing from the import undo record.', $columnName));
            }
            $clauses[] = $this->database->quoteIdentifier($columnName) . ' = ?';
            $bindings[] = $key[$columnName];
        }

        return [implode(' AND ', $clauses), $bindings];
    }

    /**
     * @return array{columns: list<string>, rows: list<array<string, string|null>>}
     */
    private function parseCsv(string $contents): array
    {
        return $this->parseDelimited($contents, ',');
    }

    /** @return array{columns: list<string>, rows: list<array<string, string|null>>} */
    private function parseDelimited(string $contents, string $delimiter): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw InvalidBrowseRequestException::create('Unable to read the uploaded CSV file.');
        }

        try {
            if (fwrite($stream, $contents) !== strlen($contents)) {
                throw InvalidBrowseRequestException::create('Unable to read the uploaded CSV file.');
            }
            rewind($stream);

            $header = null;
            while (($record = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                if ($this->isEmptyRecord($record)) {
                    continue;
                }
                $header = array_map(
                    static fn(mixed $value): string => trim((string) $value),
                    $record
                );
                if (isset($header[0])) {
                    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]) ?? $header[0];
                }
                break;
            }

            if ($header === null || $header === [] || in_array('', $header, true)) {
                throw InvalidBrowseRequestException::create('The delimited file needs a header row with column names.');
            }
            if (count(array_unique($header)) !== count($header)) {
                throw InvalidBrowseRequestException::create('The delimited file contains duplicate column names.');
            }

            $rows = [];
            while (($record = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                if ($this->isEmptyRecord($record)) {
                    continue;
                }
                if (count($record) !== count($header)) {
                    throw InvalidBrowseRequestException::create(sprintf(
                        'Delimited row %d has %d values; expected %d.',
                        count($rows) + 2,
                        count($record),
                        count($header)
                    ));
                }
                $rows[] = array_combine($header, array_map(
                    static fn(mixed $value): string => (string) ($value ?? ''),
                    $record
                ));
                $this->assertRowLimit(count($rows));
            }
        } finally {
            fclose($stream);
        }

        if ($rows === []) {
            throw InvalidBrowseRequestException::create('The delimited file must contain at least one data row.');
        }

        return ['columns' => $header, 'rows' => $rows];
    }

    /** @return array{columns: list<string>, rows: list<array<string, string|null>>} */
    private function parseJsonLines(string $contents): array
    {
        $rows = [];
        $columns = [];
        foreach (preg_split('/\R/', trim($contents)) ?: [] as $lineNumber => $line) {
            if (trim($line) === '') {
                continue;
            }
            try {
                $record = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw InvalidBrowseRequestException::create(sprintf('JSON Lines row %d is invalid: %s', $lineNumber + 1, $exception->getMessage()));
            }
            if (!is_array($record) || $record === [] || array_is_list($record)) {
                throw InvalidBrowseRequestException::create(sprintf('JSON Lines row %d must be an object.', $lineNumber + 1));
            }
            $row = [];
            foreach ($record as $column => $value) {
                if (!is_string($column) || $column === '') {
                    throw InvalidBrowseRequestException::create(sprintf('JSON Lines row %d has an invalid column name.', $lineNumber + 1));
                }
                $row[$column] = $this->jsonCell($value, $column);
                $columns[$column] = true;
            }
            $rows[] = $row;
            $this->assertRowLimit(count($rows));
        }
        if ($rows === []) {
            throw InvalidBrowseRequestException::create('JSON Lines must contain at least one object.');
        }
        return ['columns' => array_keys($columns), 'rows' => $rows];
    }

    /**
     * @return array{columns: list<string>, rows: list<array<string, string|null>>}
     */
    private function parseJson(string $contents): array
    {
        try {
            $data = json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw InvalidBrowseRequestException::create('Invalid JSON: ' . $exception->getMessage());
        }

        if (!is_array($data) || !array_is_list($data) || $data === []) {
            throw InvalidBrowseRequestException::create('JSON must be a non-empty array of row objects.');
        }
        $this->assertRowLimit(count($data));

        $columns = [];
        $rows = [];
        foreach ($data as $index => $record) {
            if (!is_array($record) || $record === [] || array_is_list($record)) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'JSON row %d must be an object with column names as keys.',
                    $index + 1
                ));
            }
            $row = [];
            foreach ($record as $column => $value) {
                if (!is_string($column) || $column === '') {
                    throw InvalidBrowseRequestException::create(sprintf('JSON row %d has an invalid column name.', $index + 1));
                }
                $row[$column] = $this->jsonCell($value, $column);
                $columns[$column] = true;
            }
            $rows[] = $row;
        }

        return ['columns' => array_keys($columns), 'rows' => $rows];
    }

    private function jsonCell(mixed $value, string $column): ?string
    {
        if ($value === null || is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            try {
                return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } catch (JsonException $exception) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'JSON value for column "%s" cannot be encoded: %s',
                    $column,
                    $exception->getMessage()
                ));
            }
        }

        throw InvalidBrowseRequestException::create(sprintf('JSON value for column "%s" is unsupported.', $column));
    }

    /**
     * @param list<string> $columns
     * @param array<mixed> $rows
     * @return list<array<string, string|null>>
     */
    private function normalizeRows(TableInfo $info, array $columns, array $rows): array
    {
        foreach ($columns as $column) {
            if (!$info->hasColumn($column)) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'Column "%s" does not exist in table "%s".',
                    $column,
                    $info->name
                ));
            }
            if ($info->column($column)->isBinary()) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'Binary column "%s" cannot be imported from CSV or JSON.',
                    $column
                ));
            }
        }

        $normalized = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                throw InvalidBrowseRequestException::create('The import preview is invalid. Upload the file again.');
            }
            $values = [];
            foreach ($columns as $columnName) {
                if (!array_key_exists($columnName, $row)) {
                    continue;
                }
                $column = $info->column($columnName);
                $value = $row[$columnName];
                if (!is_string($value) && $value !== null) {
                    throw InvalidBrowseRequestException::create('The import preview contains an invalid cell. Upload the file again.');
                }

                if ($value === '' || $value === null) {
                    if ($column->nullable) {
                        $values[$columnName] = null;
                    } elseif (!$column->autoIncrement && $column->defaultValue === null) {
                        throw InvalidBrowseRequestException::create(sprintf(
                            'Row %d is missing a value for required column "%s".',
                            $index + 1,
                            $columnName
                        ));
                    }
                    continue;
                }

                $values[$columnName] = $value;
            }

            foreach ($info->columns as $column) {
                if ($column->isBinary() || $column->nullable || $column->autoIncrement
                    || $column->defaultValue !== null || array_key_exists($column->name, $values)) {
                    continue;
                }
                throw InvalidBrowseRequestException::create(sprintf(
                    'Row %d is missing a value for required column "%s".',
                    $index + 1,
                    $column->name
                ));
            }
            $normalized[] = $values;
        }

        if ($normalized === [] || count($normalized) > self::MAX_ROWS) {
            throw InvalidBrowseRequestException::create(sprintf(
                'An import must contain between 1 and %d rows.',
                self::MAX_ROWS
            ));
        }

        return $normalized;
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

    private function assertFileSize(string $contents): void
    {
        if ($contents === '') {
            throw InvalidBrowseRequestException::create('The uploaded file is empty.');
        }
        if (strlen($contents) > self::MAX_FILE_BYTES) {
            throw InvalidBrowseRequestException::create(sprintf(
                'Import files are limited to %d KiB.',
                intdiv(self::MAX_FILE_BYTES, 1024)
            ));
        }
    }

    private function assertRowLimit(int $count): void
    {
        if ($count > self::MAX_ROWS) {
            throw InvalidBrowseRequestException::create(sprintf(
                'Imports are limited to %d rows.',
                self::MAX_ROWS
            ));
        }
    }

    /**
     * @param array<mixed> $record
     */
    private function isEmptyRecord(array $record): bool
    {
        return $record === [] || (count($record) === 1 && ($record[0] ?? null) === null);
    }
}
