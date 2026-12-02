<?php

declare(strict_types=1);

namespace Zara\Studio\Browsing;

use Zara\Database\Query\Internal\SortDirection;
use Zara\Studio\Schema\Dto\TableInfo;

/** One page of results plus the metadata the grid needs to render itself. */
final class RowPage
{
    /**
     * @param TableInfo                  $table   inspected schema (columns, PK)
     * @param list<array<string, mixed>> $rows    raw values from the engine
     * @param int                        $total   count of rows matching the filters
     * @param int                        $page    effective (clamped) page
     * @param int                        $perPage effective (clamped) rows per page
     * @param list<Filter>               $appliedFilters
     */
    public function __construct(
        public readonly TableInfo $table,
        public readonly array $rows,
        public readonly int $total,
        public readonly int $page,
        public readonly int $perPage,
        public readonly int $lastPage,
        public readonly ?string $sortColumn = null,
        public readonly ?SortDirection $sortDirection = null,
        public readonly array $appliedFilters = [],
    ) {
    }
}
