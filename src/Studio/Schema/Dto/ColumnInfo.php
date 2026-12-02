<?php

declare(strict_types=1);

namespace Zara\Studio\Schema\Dto;

/** Immutable description of one table column, as reported by the engine. */
final class ColumnInfo
{
    /** Above this declared length a one-line field hides too much to edit safely. */
    private const MULTILINE_FROM_LENGTH = 120;

    public function __construct(
        public readonly string $name,
        public readonly string $nativeType,
        public readonly LogicalType $logicalType,
        public readonly bool $nullable,
        public readonly ?string $defaultValue,
        public readonly bool $autoIncrement,
        public readonly bool $unsigned,
        public readonly ?int $length,
        public readonly ?int $precision,
        public readonly ?int $scale,
        public readonly array $declaredValues = [],
        public readonly bool $multipleChoice = false,
        public readonly bool $multipleChoiceJson = false,
    ) {
    }

    public function isNumeric(): bool
    {
        return $this->logicalType->isNumeric();
    }

    public function isBinary(): bool
    {
        return $this->logicalType === LogicalType::Binary;
    }

    /**
     * The literals an enum column accepts, read back from the native type the
     * engine spells in full ("enum('a','b')" in MySQL COLUMN_TYPE). PostgreSQL
     * exposes enum labels through its catalogs, and other emulated enums carry
     * the values read from their generated constraints.
     *
     * @return list<string>
     */
    public function allowedValues(): array
    {
        if ($this->declaredValues !== []) {
            return $this->declaredValues;
        }

        if (!preg_match('/^(?:enum|set)\((.+)\)$/i', $this->nativeType, $matches)) {
            return [];
        }

        $source = $matches[1];
        $length = strlen($source);
        $offset = 0;
        $values = [];

        while ($offset < $length) {
            while ($offset < $length && ctype_space($source[$offset])) {
                ++$offset;
            }

            if ($offset >= $length || $source[$offset] !== "'") {
                return [];
            }
            ++$offset;

            $label = '';
            $closed = false;
            while ($offset < $length) {
                $char = $source[$offset++];

                if ($char === '\\' && $offset < $length) {
                    $escaped = $source[$offset++];
                    $label .= match ($escaped) {
                        '0' => "\0",
                        'b' => "\x08",
                        'n' => "\n",
                        'r' => "\r",
                        't' => "\t",
                        'Z' => "\x1A",
                        default => $escaped,
                    };
                    continue;
                }

                if ($char === "'") {
                    if ($offset < $length && $source[$offset] === "'") {
                        $label .= "'";
                        ++$offset;
                        continue;
                    }

                    $closed = true;
                    break;
                }

                $label .= $char;
            }

            if (!$closed) {
                return [];
            }
            $values[] = $label;

            while ($offset < $length && ctype_space($source[$offset])) {
                ++$offset;
            }
            if ($offset === $length) {
                return $values;
            }
            if ($source[$offset] !== ',') {
                return [];
            }
            ++$offset;
        }

        return $values === [] ? [] : $values;
    }

    /** Whether the value needs more room than one line to be editable. */
    public function isMultiline(): bool
    {
        if ($this->allowedValues() !== [] || $this->multipleChoice) {
            return false; // an enum label is one of a handful of short words
        }

        return match ($this->logicalType) {
            LogicalType::Text, LogicalType::Json => true,
            // An unbounded character column (Postgres `character varying`
            // without a length) has nothing to hold the value back.
            LogicalType::String => $this->length === null || $this->length > self::MULTILINE_FROM_LENGTH,
            default => false,
        };
    }

    /**
     * Native type with size information for display, e.g. "varchar(255)"
     * or "decimal(10,2)".
     */
    public function typeLabel(): string
    {
        // MySQL reports COLUMN_TYPE ("varchar(100)", "decimal(10,2)") and
        // SQLite the declared type, so the size is already spelled out there;
        // appending it again would print "varchar(100)(100)".
        if (str_contains($this->nativeType, '(')) {
            return $this->nativeType;
        }

        if ($this->logicalType === LogicalType::Decimal && $this->precision !== null) {
            return sprintf(
                '%s(%d%s)',
                $this->nativeType,
                $this->precision,
                $this->scale !== null && $this->scale > 0 ? ',' . $this->scale : ''
            );
        }

        if ($this->length !== null && in_array($this->logicalType, [LogicalType::String, LogicalType::Binary], true)) {
            return sprintf('%s(%d)', $this->nativeType, $this->length);
        }

        return $this->nativeType;
    }
}
