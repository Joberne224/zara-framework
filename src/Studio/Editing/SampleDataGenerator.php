<?php

declare(strict_types=1);

namespace Zara\Studio\Editing;

use DateTimeImmutable;
use Zara\Database\DatabaseInterface;
use Zara\Studio\Exception\InvalidBrowseRequestException;
use Zara\Studio\Exception\ReadOnlyTableException;
use Zara\Studio\Exception\UnknownTableException;
use Zara\Studio\Schema\Dto\ColumnInfo;
use Zara\Studio\Schema\Dto\LogicalType;
use Zara\Studio\Schema\Dto\TableInfo;
use Zara\Studio\Schema\SchemaInspectorInterface;

final class SampleDataGenerator
{
    public const MAX_ROWS = 100;

    public function __construct(
        private readonly DatabaseInterface $database,
        private readonly SchemaInspectorInterface $inspector,
        private readonly RowEditorInterface $editor,
    ) {
    }

    public function generate(string $table, int $count): int
    {
        if ($count < 1 || $count > self::MAX_ROWS) {
            throw InvalidBrowseRequestException::create(sprintf(
                'Choose between 1 and %d sample rows.',
                self::MAX_ROWS
            ));
        }

        if (!$this->inspector->hasTable($table)) {
            throw UnknownTableException::forTable($table);
        }

        $info = $this->inspector->inspectTable($table);
        if (!$info->isEditable()) {
            throw ReadOnlyTableException::forTable($table);
        }

        $foreignValues = $this->requiredForeignKeyValues($info);
        $existingRows = (int) $this->database->fetchColumn(sprintf(
            'SELECT COUNT(*) FROM %s',
            $this->database->quoteIdentifier($info->name)
        ));
        $rows = [];
        $now = new DateTimeImmutable();
        for ($index = 1; $index <= $count; ++$index) {
            $rowNumber = $existingRows + $index;
            $values = $foreignValues;
            foreach ($info->columns as $column) {
                if (array_key_exists($column->name, $values)
                    || $column->autoIncrement
                    || $column->defaultValue !== null) {
                    continue;
                }

                if ($column->isBinary()) {
                    if (!$column->nullable) {
                        throw InvalidBrowseRequestException::create(sprintf(
                            'Cannot generate required binary column "%s".',
                            $column->name
                        ));
                    }
                    continue;
                }

                $value = $this->sampleValue($info->name, $column, $rowNumber, $now);
                if ($value !== null) {
                    $values[$column->name] = $value;
                } elseif (!$column->nullable) {
                    throw InvalidBrowseRequestException::create(sprintf(
                        'Cannot generate a value for required column "%s" (%s).',
                        $column->name,
                        $column->typeLabel()
                    ));
                }
            }
            $rows[] = $values;
        }

        return $this->database->transaction(function () use ($info, $rows): int {
            foreach ($rows as $values) {
                $this->editor->create($info->name, $values);
            }

            return count($rows);
        });
    }

    /**
     * @return array<string, string>
     */
    private function requiredForeignKeyValues(TableInfo $table): array
    {
        $values = [];
        foreach ($table->foreignKeys as $foreignKey) {
            $required = false;
            foreach ($foreignKey->columns as $columnName) {
                if (!$table->column($columnName)->nullable
                    && $table->column($columnName)->defaultValue === null) {
                    $required = true;
                    break;
                }
            }
            if (!$required) {
                continue;
            }
            if (count($foreignKey->columns) !== count($foreignKey->referencedColumns)
                || $foreignKey->columns === []) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'Cannot generate values for foreign key "%s".',
                    $foreignKey->name
                ));
            }

            $columns = array_map(
                fn(string $column): string => $this->database->quoteIdentifier($column),
                $foreignKey->referencedColumns
            );
            $rows = $this->database->query(sprintf(
                'SELECT %s FROM %s LIMIT 1',
                implode(', ', $columns),
                $this->database->quoteIdentifier($foreignKey->referencedTable)
            ));
            $reference = $rows[0] ?? null;
            if ($reference === null) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'Add a row to referenced table "%s" before generating rows for "%s".',
                    $foreignKey->referencedTable,
                    $table->name
                ));
            }

            foreach ($foreignKey->columns as $index => $columnName) {
                $referenceColumn = $foreignKey->referencedColumns[$index];
                $value = $reference[$referenceColumn] ?? null;
                if ($value === null) {
                    throw InvalidBrowseRequestException::create(sprintf(
                        'The referenced value for "%s" is NULL; sample rows cannot satisfy this foreign key.',
                        $foreignKey->name
                    ));
                }
                $values[$columnName] = (string) $value;
            }
        }

        return $values;
    }

    private function sampleValue(string $table, ColumnInfo $column, int $rowNumber, DateTimeImmutable $now): ?string
    {
        $choices = $column->allowedValues();
        if ($column->multipleChoice) {
            if ($choices === []) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'Cannot generate values for set column "%s": its declared choices are unavailable.',
                    $column->name,
                ));
            }
            $selected = [$choices[($rowNumber - 1) % count($choices)]];

            return $column->multipleChoiceJson
                ? json_encode($selected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                : implode(',', $selected);
        }
        if ($choices !== []) {
            return $choices[($rowNumber - 1) % count($choices)];
        }

        return match ($column->logicalType) {
            LogicalType::Int, LogicalType::BigInt => (string) $rowNumber,
            LogicalType::Decimal => $this->decimalSample($column, $rowNumber),
            LogicalType::Float => $rowNumber . '.5',
            LogicalType::Bool => $rowNumber % 2 === 1 ? 'true' : 'false',
            LogicalType::String, LogicalType::Text => $this->textSample($table, $column, $rowNumber),
            LogicalType::Json => json_encode(
                ['sample' => true, 'row' => $rowNumber],
                JSON_THROW_ON_ERROR
            ),
            LogicalType::Date => $now->modify(sprintf('+%d days', $rowNumber - 1))->format('Y-m-d'),
            LogicalType::DateTime => $now->modify(sprintf('+%d seconds', $rowNumber - 1))->format('Y-m-d H:i:s'),
            LogicalType::Time => sprintf('%02d:%02d:%02d', intdiv($rowNumber - 1, 60), ($rowNumber - 1) % 60, 0),
            LogicalType::Binary, LogicalType::Unknown => null,
        };
    }

    private function decimalSample(ColumnInfo $column, int $rowNumber): string
    {
        $scale = $column->scale ?? 0;
        if ($scale < 1) {
            return (string) $rowNumber;
        }

        return $rowNumber . '.' . str_repeat('0', min($scale, 12));
    }

    private function textSample(string $table, ColumnInfo $column, int $rowNumber): string
    {
        $name = strtolower($column->name);
        $suffix = base_convert((string) $rowNumber, 10, 36);
        if (str_contains($name, 'email')) {
            $value = 'u' . $suffix . '@example.test';
            if ($column->length !== null && mb_strlen($value) > $column->length) {
                $value = $suffix . '@x.test';
                if (mb_strlen($value) > $column->length) {
                    throw InvalidBrowseRequestException::create(sprintf(
                        'Column "%s" is too short to hold a sample email address.',
                        $column->name
                    ));
                }
            }
            return $value;
        } elseif (str_contains($name, 'uuid')) {
            $hex = substr(hash('sha256', $table . "\0" . $column->name . "\0" . $rowNumber), 0, 32);
            $value = sprintf(
                '%s-%s-4%s-%s%s-%s',
                substr($hex, 0, 8),
                substr($hex, 8, 4),
                substr($hex, 13, 3),
                dechex((hexdec($hex[16]) & 3) | 8),
                substr($hex, 17, 3),
                substr($hex, 20, 12)
            );
        } elseif (preg_match('/(^|_)(name|title|label)(_|$)/', $name) === 1) {
            $value = 'Sample ' . $rowNumber;
        } else {
            $value = 'sample_' . $suffix;
        }

        if ($column->length !== null && mb_strlen($value) > $column->length) {
            if ($column->length < mb_strlen($suffix)) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'Column "%s" is too short to hold distinct sample values.',
                    $column->name
                ));
            }
            $prefixLength = $column->length - mb_strlen($suffix);
            $value = mb_substr($value, 0, $prefixLength) . $suffix;
        }

        return $value;
    }
}
