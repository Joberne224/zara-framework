<?php

declare(strict_types=1);

namespace Zara\Studio\Browsing;

use Zara\Database\Query\Internal\SortDirection;
use Zara\Studio\Exception\InvalidBrowseRequestException;

/**
 * Immutable description of one data-grid request. Values are kept raw here;
 * schema validation (column allowlist, numeric coercion) happens in
 * DataBrowser against the inspected table.
 */
final class BrowseRequest
{
    public const MIN_PER_PAGE = 1;
    public const MAX_PER_PAGE = 200;

    /**
     * @param list<Filter> $filters
     */
    public function __construct(
        public readonly string $table,
        public readonly int $page = 1,
        public readonly int $perPage = 25,
        public readonly ?string $sortColumn = null,
        public readonly SortDirection $sortDirection = SortDirection::Asc,
        public readonly array $filters = [],
        public readonly ?string $search = null,
    ) {
        if ($table === '') {
            throw InvalidBrowseRequestException::create('A browse request needs a table name.');
        }

        if ($page < 1) {
            throw InvalidBrowseRequestException::create('Page must be >= 1.');
        }

        if ($perPage < self::MIN_PER_PAGE || $perPage > self::MAX_PER_PAGE) {
            throw InvalidBrowseRequestException::create(sprintf(
                'Rows per page must be between %d and %d.',
                self::MIN_PER_PAGE,
                self::MAX_PER_PAGE
            ));
        }
        if ($search !== null && mb_strlen($search) > 200) {
            throw InvalidBrowseRequestException::create('Search text must be 200 characters or fewer.');
        }
    }

    public static function forTable(string $table): self
    {
        return new self($table);
    }

    /**
     * Parses grid query parameters. perPage is clamped into [1, 200] and
     * page floored at 1 (out-of-range pages are clamped later against the
     * real row count), so garbage input degrades instead of erroring.
     *
     * @param list<Filter> $filters
     */
    public static function fromHttp(
        string $table,
        ?string $page,
        ?string $perPage,
        ?string $sort,
        ?string $direction,
        array $filters = [],
        ?string $search = null,
    ): self {
        $parsedPage = $page === null || $page === '' ? 1 : max(1, (int) $page);
        $parsedPerPage = RowPager::clampPerPage($perPage === null || $perPage === '' ? 25 : (int) $perPage);
        $sortDirection = strtolower((string) $direction) === 'desc' ? SortDirection::Desc : SortDirection::Asc;

        return new self($table, $parsedPage, $parsedPerPage, ($sort === null || $sort === '') ? null : $sort, $sortDirection, $filters, $search === '' ? null : $search);
    }

    public function withPage(int $page): self
    {
        return new self($this->table, $page, $this->perPage, $this->sortColumn, $this->sortDirection, $this->filters, $this->search);
    }

    public function withPerPage(int $perPage): self
    {
        return new self($this->table, $this->page, $perPage, $this->sortColumn, $this->sortDirection, $this->filters, $this->search);
    }

    public function withSort(?string $column, SortDirection $direction = SortDirection::Asc): self
    {
        return new self($this->table, $this->page, $this->perPage, $column, $direction, $this->filters, $this->search);
    }

    /**
     * @param list<Filter> $filters
     */
    public function withFilters(array $filters): self
    {
        return new self($this->table, $this->page, $this->perPage, $this->sortColumn, $this->sortDirection, array_values($filters), $this->search);
    }

    /** Offset is intentionally not exposed: it is derived after clamping. */
    public function offset(int $lastPage): int
    {
        return (RowPager::clampPage($this->page, $lastPage) - 1) * $this->perPage;
    }
}
