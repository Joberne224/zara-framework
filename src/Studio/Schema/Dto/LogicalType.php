<?php

declare(strict_types=1);

namespace Zara\Studio\Schema\Dto;

/**
 * Engine-neutral classification of a column's native type, used by the
 * browser to pick filters, forms and display rules. Native type strings
 * are kept alongside for display.
 */
enum LogicalType: string
{
    case Int = 'int';
    case BigInt = 'bigint';
    case Decimal = 'decimal';
    case Float = 'float';
    case Bool = 'bool';
    case String = 'string';
    case Text = 'text';
    case Date = 'date';
    case DateTime = 'datetime';
    case Time = 'time';
    case Binary = 'binary';
    case Json = 'json';
    case Unknown = 'unknown';

    public function isNumeric(): bool
    {
        return match ($this) {
            self::Int, self::BigInt, self::Decimal, self::Float => true,
            default => false,
        };
    }

    /**
     * Normalizes an information_schema/PRAGMA DATA_TYPE (lowercase, no
     * display length) plus the extra flags dialects expose.
     *
     * @param string $nativeType lowercased DATA_TYPE from the engine
     * @param bool $tinyIntAsBoolean MySQL reports TINYINT(1) as bool
     */
    public static function fromEngine(string $nativeType, bool $tinyIntAsBoolean = false): self
    {
        if ($tinyIntAsBoolean) {
            return self::Bool;
        }

        return match ($nativeType) {
            'tinyint', 'smallint', 'mediumint', 'integer', 'int', 'int2', 'int4', 'serial', 'serial4' => self::Int,
            'bigint', 'int8', 'bigserial' => self::BigInt,
            'decimal', 'numeric' => self::Decimal,
            'float', 'double', 'real', 'double precision', 'dec', 'fixed' => self::Float,
            'bool', 'boolean' => self::Bool,
            'char', 'varchar', 'bpchar', 'character', 'character varying', 'nchar', 'nvarchar', 'citext', 'uuid', 'enum', 'set' => self::String,
            'text', 'tinytext', 'mediumtext', 'longtext', 'long', 'clob', 'ntext' => self::Text,
            'date' => self::Date,
            'datetime', 'timestamp', 'timestamptz', 'timestamp with time zone', 'timestamp without time zone' => self::DateTime,
            'time', 'timetz', 'time with time zone', 'time without time zone' => self::Time,
            'binary', 'varbinary', 'blob', 'tinyblob', 'mediumblob', 'longblob', 'bytea' => self::Binary,
            'json', 'jsonb' => self::Json,
            default => self::Unknown,
        };
    }
}
