<?php

declare(strict_types=1);

namespace Zara\Studio\Browsing;

/**
 * Pagination math with two guarantees:
 * - perPage is always within [BrowseRequest::MIN_PER_PAGE, MAX_PER_PAGE];
 * - a page past the last page is clamped, so OFFSET can never exceed the
 *   row count — even when the client sends PHP_INT_MAX.
 */
final class RowPager
{
    public static function clampPerPage(int $perPage): int
    {
        return max(
            BrowseRequest::MIN_PER_PAGE,
            min(BrowseRequest::MAX_PER_PAGE, $perPage)
        );
    }

    public static function lastPage(int $total, int $perPage): int
    {
        return max(1, (int) ceil($total / $perPage));
    }

    public static function clampPage(int $page, int $lastPage): int
    {
        return max(1, min($page, $lastPage));
    }

    /**
     * Computed after clampPage(), so ($page - 1) * $perPage stays below
     * $total and cannot overflow for any reachable table size.
     */
    public static function offset(int $page, int $lastPage, int $perPage): int
    {
        return (self::clampPage($page, $lastPage) - 1) * $perPage;
    }

    private function __construct()
    {
        // Static-only helper, never instantiated.
    }
}
