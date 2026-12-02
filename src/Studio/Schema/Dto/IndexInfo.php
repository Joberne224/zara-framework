<?php

declare(strict_types=1);

namespace Zara\Studio\Schema\Dto;

/** Immutable description of one index, columns in index order. */
final class IndexInfo
{
    /**
     * @param list<string> $columns
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $unique,
        public readonly bool $primary,
        public readonly array $columns,
    ) {
    }
}
