<?php

declare(strict_types=1);

namespace Zara\Studio\Browsing;

use Zara\Studio\Exception\InvalidBrowseRequestException;

/** A single column filter as submitted by the browser UI (raw, unvalidated). */
final class Filter
{
    public function __construct(
        public readonly string $column,
        public readonly FilterOperator $operator,
        public readonly ?string $value = null,
    ) {
    }

    public static function fromRequest(string $column, string $operator, ?string $value): ?self
    {
        if ($column === '') {
            return null;
        }

        $filterOperator = FilterOperator::tryFrom($operator);
        if ($filterOperator === null) {
            throw InvalidBrowseRequestException::create(
                sprintf('Unknown filter operator "%s" on column "%s".', $operator, self::sanitize($column))
            );
        }

        return new self($column, $filterOperator, $value);
    }

    private static function sanitize(string $name): string
    {
        return substr(preg_replace('/[\x00-\x1F\x7F]/', '?', $name) ?? '', 0, 64);
    }
}
