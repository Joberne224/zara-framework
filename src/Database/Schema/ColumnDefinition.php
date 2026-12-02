<?php
declare(strict_types=1);

namespace Zara\Database\Schema;

/**
 * Describes a column to create. Structural properties (name, type, length,
 * precision, scale) are fixed at construction; modifiers (nullable, default,
 * unique, unsigned, autoIncrement) remain mutable and chainable, allowing
 * fluent Blueprint definitions such as:
 * $table->string('email')->unique()->nullable().
 */
final class ColumnDefinition
{
    private bool $nullable = false;
    private bool $hasDefault = false;
    private mixed $default = null;
    private bool $unique = false;
    private bool $unsigned = false;
    private bool $autoIncrement = false;
    private bool $primary = false;

    public function __construct(
        public readonly string $name,
        public readonly ColumnType $type,
        public readonly ?int $length = null,
        public readonly ?int $precision = null,
        public readonly ?int $scale = null,
        public readonly array $allowedValues = [],
    ) {
        if (in_array($type, [ColumnType::String, ColumnType::Binary], true)
            && ($length === null || $length < 1)) {
            throw new \InvalidArgumentException('String and binary column lengths must be positive.');
        }
        if ($type === ColumnType::Decimal && ($precision === null || $precision < 1 || $scale === null || $scale < 0 || $scale > $precision)) {
            throw new \InvalidArgumentException('Decimal precision must be positive and scale must be between zero and precision.');
        }
        if (in_array($type, [ColumnType::Enum, ColumnType::Set], true)) {
            self::validateAllowedValues($allowedValues, $type === ColumnType::Set);
        } elseif ($allowedValues !== []) {
            throw new \InvalidArgumentException('Allowed values can only be supplied for enum and set columns.');
        }
    }

    /**
     * @param list<string> $values
     */
    public static function validateAllowedValues(array $values, bool $multipleChoice = false): void
    {
        if ($values === [] || !array_is_list($values) || count($values) > 64) {
            throw new \InvalidArgumentException('Enum and set columns require between 1 and 64 allowed values.');
        }

        foreach ($values as $value) {
            if (!is_string($value) || $value === '' || strlen($value) > 255
                || str_contains($value, '\\')
                || ($multipleChoice && str_contains($value, ','))
                || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new \InvalidArgumentException(
                    'Allowed values must be non-empty strings up to 255 bytes without backslashes or control characters.'
                        . ($multipleChoice ? ' Set values cannot contain commas.' : '')
                );
            }
        }

        if (count(array_unique($values)) !== count($values)) {
            throw new \InvalidArgumentException('Allowed values must be unique.');
        }
    }

    public function nullable(bool $nullable = true): static
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function default(mixed $value): static
    {
        $this->hasDefault = true;
        $this->default = $value;

        return $this;
    }

    public function unique(bool $unique = true): static
    {
        $this->unique = $unique;

        return $this;
    }

    /**
     * Has no effect on Postgres/SQLite, which have no concept of an unsigned
     * numeric column. Each Grammar ignores this modifier if its driver does
     * not support it, rather than raising an error.
     */
    public function unsigned(bool $unsigned = true): static
    {
        $this->unsigned = $unsigned;

        return $this;
    }

    public function autoIncrement(bool $autoIncrement = true): static
    {
        $this->autoIncrement = $autoIncrement;

        return $this;
    }

    public function primary(bool $primary = true): static
    {
        $this->primary = $primary;

        return $this;
    }

    public function isNullable(): bool
    {
        return $this->nullable;
    }

    public function hasDefault(): bool
    {
        return $this->hasDefault;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function isUnique(): bool
    {
        return $this->unique;
    }

    public function isUnsigned(): bool
    {
        return $this->unsigned;
    }

    public function isAutoIncrement(): bool
    {
        return $this->autoIncrement;
    }

    public function isPrimary(): bool
    {
        return $this->primary;
    }
}
