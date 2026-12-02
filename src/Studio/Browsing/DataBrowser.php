<?php

declare(strict_types=1);

namespace Zara\Studio\Browsing;

use Zara\Database\DatabaseInterface;
use Zara\Studio\Exception\UnknownTableException;
use Zara\Studio\Schema\SchemaInspectorInterface;

/**
 * Read-only data browsing: everything (column allowlist, primary-key tie
 * breakers, page clamping, LIKE literal-ness, binary masking) is enforced
 * through StudioSqlBuilder against an inspected table.
 */
final class DataBrowser implements DataBrowserInterface
{
    public function __construct(
        private readonly DatabaseInterface $database,
        private readonly SchemaInspectorInterface $inspector,
        private readonly StudioSqlBuilder $builder,
    ) {
    }

    public function browse(BrowseRequest $request): RowPage
    {
        if (!$this->inspector->hasTable($request->table)) {
            throw UnknownTableException::forTable($request->table);
        }

        $table = $this->inspector->inspectTable($request->table);

        $where = $this->builder->whereClause($table, $request->filters, $request->search);
        $whereSql = $where['sql'];
        $bindings = $where['bindings'];
        $orderSql = $this->builder->orderClause($table, $request->sortColumn, $request->sortDirection);

        $total = (int) $this->database->fetchColumn($this->builder->buildCount($table, $whereSql), $bindings);
        $perPage = $request->perPage;
        $lastPage = RowPager::lastPage($total, $perPage);
        $offset = RowPager::offset($request->page, $lastPage, $perPage);
        $page = RowPager::clampPage($request->page, $lastPage);

        $rows = $total === 0
            ? []
            : $this->database->query(
                $this->builder->buildSelect($table, $perPage, $offset, $whereSql, $orderSql, $bindings),
                $bindings
            );

        return new RowPage(
            $table,
            $rows,
            $total,
            $page,
            $perPage,
            $lastPage,
            $request->sortColumn,
            $request->sortColumn === null ? null : $request->sortDirection,
            $request->filters,
        );
    }
}
