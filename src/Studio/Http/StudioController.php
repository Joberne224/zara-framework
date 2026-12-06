<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use Zara\Core\Error\HttpException\NotFoundException;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\ParameterBag;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Http\Response;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\Exceptions\ConnectionException;
use Zara\Database\Exceptions\QueryException;
use Zara\Database\Exceptions\TransactionException;
use Zara\Database\Query\Internal\SortDirection;
use Zara\Studio\Browsing\BrowseRequest;
use Zara\Studio\Browsing\Filter;
use Zara\Studio\Browsing\FilterOperator;
use Zara\Studio\Browsing\RowPage;
use Zara\Studio\Browsing\StudioFieldSpecFactory;
use Zara\Studio\Browsing\ValueRenderer;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\Studio\Editing\SampleDataGenerator;
use Zara\Studio\Editing\SqlScriptImporter;
use Zara\Studio\Editing\TabularDataImporter;
use Zara\Studio\Exception\InvalidBrowseRequestException;
use Zara\Studio\Exception\StudioException;
use Zara\Studio\Exception\UnknownTableException;
use Zara\Studio\Schema\Dto\ColumnInfo;
use Zara\Studio\Schema\Dto\LogicalType;
use Zara\Studio\Schema\Dto\TableInfo;
use Zara\View\Interfaces\ViewInterface;
use Zara\View\RawHtml;

/**
 * The Studio database overview, table list, data grid, and row forms.
 * Deliberately not an AbstractController — that one wires the application's
 * view service, while Studio renders through its own template root (see
 * StudioResources).
 *
 * Every action re-asserts the gate, so the module cannot be dispatched around
 * by a routing mistake. Nothing here builds SQL: HTTP input is mapped onto
 * BrowseRequest/Filter values and handed to the browsing and editing layer,
 * which validates identifiers against the inspected schema.
 */
final class StudioController
{
    use StudioControllerSupport;

    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioConnectionManager $connections,
        private readonly ValueRenderer $renderer,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
        private readonly StudioFieldSpecFactory $fieldSpecFactory,
        private readonly StudioImportController $imports,
    ) {
    }

    public function tables(): ResponseInterface
    {
        $this->gate->assertAnyPermission(['database.view', 'database.structure', 'database.data.read', 'database.data.write']);

        if (!$this->connections->hasProfile()) {
            return $this->render('studio/tables', [
                'pageTitle' => 'Tables · Studio',
                'dialect' => '—',
                'tableCount' => 0,
                'tables' => [],
                'databaseUnavailable' => true,
                'connectionsUrl' => $this->router->route('studio.connections'),
            ]);
        }

        $inspector = null;
        $dialect = '—';
        $tables = [];
        try {
            $inspector = $this->connections->inspector();
            $dialect = $inspector->dialectKey();
            foreach ($inspector->listTables() as $name) {
                $info = $inspector->inspectTable($name);
                $primaryKey = $info->primaryKey;

                $tables[] = [
                    'name' => $info->name,
                    'href' => $this->gridUrl($info->name, []),
                    'editable' => $info->isEditable(),
                    'columns' => count($info->columns),
                    'columnDetails' => array_map(
                        function (ColumnInfo $column) use ($primaryKey, $dialect, $info): array {
                            $isPrimary = in_array($column->name, $primaryKey, true);
                            $canEdit = !$column->autoIncrement
                                && !$isPrimary
                                && !in_array($column->logicalType, [
                                    LogicalType::Float,
                                    LogicalType::Time,
                                    LogicalType::Unknown,
                                ], true)
                                && !($dialect === 'mysql'
                                    && $column->defaultValue !== null
                                    && preg_match('/\(|\bCURRENT_(?:TIMESTAMP|DATE|TIME)\b|\bNOW\b/i', $column->defaultValue) === 1);

                            return [
                                'name' => $column->name,
                                'type' => $column->typeLabel(),
                                'nullable' => $column->nullable,
                                'primary' => $isPrimary,
                                'editable' => $canEdit,
                                'editUrl' => $this->router->route('studio.schema.alter_form', ['table' => $info->name])
                                    . '?edit=' . rawurlencode($column->name),
                            ];
                        },
                        $info->columns,
                    ),
                    'indexes' => count($info->indexes),
                    'foreignKeys' => count($info->foreignKeys),
                    'key' => implode(', ', $info->primaryKey),
                    'columnsUrl' => $this->router->route('studio.schema.alter_form', ['table' => $info->name]),
                    'designerUrl' => $this->router->route('studio.schema.designer', ['table' => $info->name]),
                    'dropUrl' => $this->router->route('studio.schema.drop', ['table' => $info->name]),
                ];
            }
        } catch (ConnectionException | QueryException) {
            return $this->render('studio/tables', [
                'pageTitle' => 'Tables · Studio',
                'dialect' => 'mysql',
                'tableCount' => 0,
                'tables' => [],
                'databaseUnavailable' => true,
                'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            ]);
        }

        return $this->render('studio/tables', [
            'pageTitle' => 'Tables',
            'dialect' => $dialect,
            'tableCount' => count($tables),
            'tables' => $tables,
            'databaseUnavailable' => false,
            'createTableUrl' => $this->router->route('studio.schema.create_form'),
        ]);
    }

    public function dataBrowser(): ResponseInterface
    {
        $this->gate->assertPermission('database.data.read');

        if (!$this->connections->hasProfile()) {
            return $this->render('studio/data-browser-index', [
                'pageTitle' => 'Data Browser · Studio',
                'activePage' => 'data-browser',
                'dialect' => '—',
                'tableCount' => 0,
                'tables' => [],
                'databaseUnavailable' => true,
            ]);
        }

        try {
            $inspector = $this->connections->inspector();
            $tables = [];
            foreach ($inspector->listTables() as $name) {
                $info = $inspector->inspectTable($name);
                $tables[] = [
                    'name' => $info->name,
                    'columns' => count($info->columns),
                    'href' => $this->gridUrl($info->name, []),
                ];
            }

            return $this->render('studio/data-browser-index', [
                'pageTitle' => 'Data Browser · Studio',
                'activePage' => 'data-browser',
                'dialect' => $inspector->dialectKey(),
                'tableCount' => count($tables),
                'tables' => $tables,
                'databaseUnavailable' => false,
            ]);
        } catch (ConnectionException | QueryException) {
            return $this->render('studio/data-browser-index', [
                'pageTitle' => 'Data Browser · Studio',
                'activePage' => 'data-browser',
                'dialect' => '—',
                'tableCount' => 0,
                'tables' => [],
                'databaseUnavailable' => true,
            ]);
        }
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) return $bytes . ' B';
        $units = ['KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;
        foreach ($units as $unit) {
            $size /= 1024;
            if ($size < 1024 || $unit === 'TB') return number_format($size, 1) . ' ' . $unit;
        }
        return '—';
    }

    public function index(): ResponseInterface
    {
        $this->gate->assertPermission('database.view');

        $profile = $this->connections->displayProfile();
        $stats = ['tables' => 0, 'views' => 0, 'size' => '—'];
        $connected = false;
        $status = 'Not connected';
        $verifiedAt = $this->connections->lastVerifiedAt();
        if ($profile !== null) {
            try {
                $this->connections->verifyActive();
                $verifiedAt = $this->connections->lastVerifiedAt();
                $connected = true;
                $status = 'Connected';
            } catch (\Throwable) {
                $status = 'Unavailable';
            }
            if ($connected) {
                try {
                    $stats['tables'] = count($this->connections->inspector()->listTables());
                    $db = $this->connections->database();
                    $driver = $profile['driver'] ?? 'mysql';
                    if ($driver === 'mysql') {
                        $stats['views'] = (int) $db->fetchColumn("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()");
                        $bytes = (int) $db->fetchColumn("SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()");
                    } elseif ($driver === 'postgres') {
                        $stats['views'] = (int) $db->fetchColumn("SELECT COUNT(*) FROM information_schema.views WHERE table_schema = current_schema()");
                        $bytes = (int) $db->fetchColumn('SELECT pg_database_size(current_database())');
                    } else {
                        $stats['views'] = (int) $db->fetchColumn("SELECT COUNT(*) FROM sqlite_master WHERE type = 'view' AND name NOT LIKE 'sqlite_%'");
                        $bytes = $this->connections->sqliteFileSizeBytes() ?? 0;
                    }
                    $stats['size'] = $this->formatBytes($bytes);
                } catch (\Throwable) {
                    $stats['size'] = 'Unavailable';
                }
            }
        }

        return $this->render('studio/database-overview', [
            'pageTitle' => 'Database overview · Studio',
            'profile' => $profile ?? [],
            'connected' => $connected,
            'connectionStatus' => $status,
            'connectionCount' => $profile === null ? 0 : 1,
            'tableCount' => $stats['tables'],
            'viewCount' => $stats['views'],
            'databaseSize' => $stats['size'],
            'lastVerified' => $verifiedAt === null ? 'Never' : date('Y-m-d H:i:s', $verifiedAt),
            'tablesUrl' => $this->router->route('studio.tables'),
            'testConnectionUrl' => $this->router->route('studio.connection.test'),
        ]);
    }

    public function browse(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.data.read');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }

        $info = $this->tableInfo($table);
        $query = $request->getQueryParams();

        try {
            $page = $this->connections->browser()->browse($this->browseRequestFrom($table, $query));
        } catch (StudioException $e) {
            // An unusable filter or sort payload is a bad request, not a server
            // error: say what was wrong and fall back to the plain grid.
            $this->session->setFlash(self::FLASH_ERROR, $e->getMessage());

            return new RedirectResponse($this->gridUrl($table, []));
        }

        return $this->render('studio/browse', $this->gridData($info, $page, $query));
    }

    public function deleteMany(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.data.write');
        $this->assertCsrfToken($request);
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }
        $info = $this->tableInfo($table);
        if (!$info->isEditable()) {
            return $this->readOnlyRedirect($info);
        }
        $post = $request->getPostParams();
        $rawRows = $post->getArray('selected');
        if ($rawRows === [] || count($rawRows) > 100) {
            $this->session->setFlash(self::FLASH_ERROR, 'Select between 1 and 100 rows to delete.');
            return new RedirectResponse($this->gridUrl($table, []));
        }
        try {
            $keys = [];
            foreach ($rawRows as $raw) {
                if (!is_string($raw)) {
                    throw InvalidBrowseRequestException::create('The selected row key is invalid.');
                }
                $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                if (!is_array($decoded) || count($decoded) !== count($info->primaryKey)) {
                    throw InvalidBrowseRequestException::create('A selected row does not include its full primary key.');
                }
                $key = [];
                foreach ($info->primaryKey as $column) {
                    if (!array_key_exists($column, $decoded) || !is_scalar($decoded[$column]) || is_bool($decoded[$column])) {
                        throw InvalidBrowseRequestException::create('A selected row has an invalid primary-key value.');
                    }
                    $key[$column] = (string) $decoded[$column];
                }
                $keys[] = $key;
            }
            $deleted = 0;
            $this->connections->database()->transaction(function () use ($info, $keys, &$deleted): void {
                foreach ($keys as $key) {
                    $deleted += $this->connections->editor()->delete($info->name, $key);
                }
            });
            $this->session->setFlash(self::FLASH_SUCCESS, sprintf('%d selected row%s deleted from "%s".', $deleted, $deleted === 1 ? '' : 's', $info->name));
        } catch (StudioException | QueryException | TransactionException | \JsonException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }
        return new RedirectResponse($this->nextUrl($post, $info));
    }

    public function showRow(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.data.read');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }
        $info = $this->tableInfo($table);
        $query = $request->getQueryParams();
        try {
            $key = $this->keyFrom($info, $query);
            $row = $this->findRow($info, $key);
        } catch (StudioException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
            return new RedirectResponse($this->gridUrl($table, $this->queryState($query)));
        }
        if ($row === null) {
            throw new NotFoundException(sprintf('No row in "%s" matches that primary key.', $info->name));
        }
        $fields = [];
        foreach ($info->columns as $column) {
            $rendered = $this->renderer->render($row[$column->name] ?? null, $column);
            $fields[] = ['name' => $column->name, 'type' => $column->typeLabel(), 'html' => new RawHtml($rendered['html'])];
        }
        return $this->render('studio/row-detail', [
            'pageTitle' => 'Record · ' . $info->name,
            'tableName' => $info->name,
            'fields' => $fields,
            'backUrl' => $this->gridUrl($info->name, $this->queryState($query)),
            'editUrl' => $this->stateUrl('studio.edit', $info->name, ['pk' => $key] + $this->queryState($query)),
        ]);
    }

    public function exportRows(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.data.read');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }
        $info = $this->tableInfo($table);
        $query = $request->getQueryParams();
        $format = strtolower($query->getString('format', 'csv'));
        if (!in_array($format, ['csv', 'json'], true)) {
            $this->session->setFlash(self::FLASH_ERROR, 'Choose CSV or JSON export.');
            return new RedirectResponse($this->gridUrl($table, $this->queryState($query)));
        }
        try {
            $requestState = $this->browseRequestFrom($table, $query)->withPage(1)->withPerPage(200);
            $first = $this->connections->browser()->browse($requestState);
            $rows = $first->rows;
            $maxRows = 10000;
            $lastPage = min($first->lastPage, (int) ceil($maxRows / 200));
            for ($pageNumber = 2; $pageNumber <= $lastPage && count($rows) < $maxRows; $pageNumber++) {
                $nextPage = $this->connections->browser()->browse($requestState->withPage($pageNumber));
                array_push($rows, ...$nextPage->rows);
            }
            $truncated = $first->total > $maxRows;
            $rows = array_slice($rows, 0, $maxRows);
        } catch (StudioException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
            return new RedirectResponse($this->gridUrl($table, $this->queryState($query)));
        }

        if ($format === 'json') {
            $exportRows = [];
            foreach ($rows as $row) {
                $exportRows[] = $this->exportRow($info, $row);
            }
            $content = json_encode($exportRows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $contentType = 'application/json; charset=utf-8';
            $extension = 'json';
        } else {
            $stream = fopen('php://temp', 'r+');
            if ($stream === false) {
                throw new \RuntimeException('Could not create export stream.');
            }
            fputcsv($stream, array_map(static fn ($column): string => $column->name, $info->columns));
            foreach ($rows as $row) {
                $values = [];
                foreach ($info->columns as $column) {
                    $value = $row[$column->name] ?? null;
                    if ($value === null) {
                        $values[] = '\\N';
                        continue;
                    }
                    $text = $column->isBinary()
                        ? sprintf('[binary %d bytes]', (int) $value)
                        : $this->renderer->formValue($value, $column);
                    if (in_array($column->logicalType, [LogicalType::String, LogicalType::Text, LogicalType::Json, LogicalType::Unknown], true)
                        && preg_match('/^[=+@\\t\\r]|^-(?!\\d)/', $text) === 1) {
                        $text = "'" . $text;
                    }
                    $values[] = $text;
                }
                fputcsv($stream, $values);
            }
            rewind($stream);
            $content = stream_get_contents($stream) ?: '';
            fclose($stream);
            $contentType = 'text/csv; charset=utf-8';
            $extension = 'csv';
        }

        $response = new Response($content, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => sprintf('attachment; filename="%s.%s"', preg_replace('/[^A-Za-z0-9_-]/', '_', $table), $extension),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        return $truncated ? $response->withHeader('X-Studio-Export-Truncated', '10000') : $response;
    }

    public function createForm(string $table): ResponseInterface
    {
        $this->gate->assertPermission('database.data.write');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }

        $info = $this->tableInfo($table);
        if (!$info->isEditable()) {
            return $this->readOnlyRedirect($info);
        }

        return $this->render('studio/row-form', $this->createFormData($info));
    }

    public function store(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.data.write');
        $this->assertCsrfToken($request);
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }

        $info = $this->tableInfo($table);
        if (!$info->isEditable()) {
            return $this->readOnlyRedirect($info);
        }

        $post = $request->getPostParams();

        try {
            $this->connections->editor()->create($info->name, $this->postedValues($info, $post, true));
        } catch (StudioException | QueryException $e) {
            // Keep submitted values in this response rather than the session;
            // database form data can contain sensitive application records.
            return $this->render('studio/row-form', $this->createFormData(
                $info,
                $this->submittedFormValues($info, $post),
                $e->getMessage()
            ));
        }

        $this->session->setFlash(self::FLASH_SUCCESS, sprintf('1 row created in "%s".', $info->name));

        return new RedirectResponse($this->nextUrl($post, $info));
    }

    public function generateSamples(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.data.write');
        $this->assertCsrfToken($request);
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }

        $info = $this->tableInfo($table);
        if (!$info->isEditable()) {
            return $this->readOnlyRedirect($info);
        }

        $countText = $request->getPostParams()->getString('count');
        if (preg_match('/^[0-9]+$/D', $countText) !== 1) {
            $this->session->setFlash(self::FLASH_ERROR, sprintf(
                'Choose between 1 and %d sample rows.',
                SampleDataGenerator::MAX_ROWS
            ));

            return new RedirectResponse($this->gridUrl($info->name, []));
        }

        try {
            $count = $this->connections->sampleDataGenerator()->generate($info->name, (int) $countText);
        } catch (StudioException | QueryException | TransactionException $e) {
            $this->session->setFlash(self::FLASH_ERROR, $e->getMessage());

            return new RedirectResponse($this->gridUrl($info->name, []));
        }

        $this->session->setFlash(
            self::FLASH_SUCCESS,
            sprintf('%d sample row(s) added to "%s". Existing rows were kept.', $count, $info->name)
        );

        return new RedirectResponse($this->gridUrl($info->name, []));
    }

    public function editForm(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.data.write');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }

        $info = $this->tableInfo($table);
        if (!$info->isEditable()) {
            return $this->readOnlyRedirect($info);
        }

        $query = $request->getQueryParams();
        try {
            $key = $this->keyFrom($info, $query);
            $row = $this->findRow($info, $key);
        } catch (StudioException $e) {
            $this->session->setFlash(self::FLASH_ERROR, $e->getMessage());

            return new RedirectResponse($this->gridUrl($info->name, $this->queryState($query)));
        }

        if ($row === null) {
            throw new NotFoundException(sprintf('No row in "%s" matches that primary key.', $info->name));
        }

        $rawValues = [];
        foreach ($info->columns as $column) {
            $rawValues[$column->name] = $row[$column->name] ?? null;
        }

        return $this->render('studio/row-form', [
            'pageTitle' => 'Edit · ' . $info->name,
            'mode' => 'edit',
            'tableName' => $info->name,
            'primaryKey' => $info->primaryKey,
            'fields' => $this->fieldSpecFactory->fieldSpecs($info, $rawValues, false),
            // The key travels in the form's hidden fields, never in this URL.
            'action' => $this->stateUrl('studio.update', $info->name, []),
            'cancelUrl' => $this->gridUrl($info->name, $this->queryState($query)),
            'nextUrl' => $this->gridUrl($info->name, $this->queryState($query)),
            'formAction' => 'Save row',
            'keyValues' => $key,
            'formError' => '',
        ]);
    }

    public function update(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.data.write');
        $this->assertCsrfToken($request);
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }

        $info = $this->tableInfo($table);
        if (!$info->isEditable()) {
            return $this->readOnlyRedirect($info);
        }

        $post = $request->getPostParams();

        try {
            $key = $this->keyFrom($info, $post);
            $affected = $this->connections->editor()->update($info->name, $key, $this->postedValues($info, $post, false));
        } catch (StudioException | QueryException $e) {
            $this->session->setFlash(self::FLASH_ERROR, $e->getMessage());

            return new RedirectResponse($this->gridUrl($info->name, $this->queryState($request->getQueryParams())));
        }

        $this->session->setFlash(
            $affected === 0 ? self::FLASH_ERROR : self::FLASH_SUCCESS,
            $affected === 0
                ? sprintf('Nothing updated: no row in "%s" matches that primary key.', $info->name)
                : sprintf('%d row%s updated in "%s".', $affected, $affected === 1 ? '' : 's', $info->name)
        );

        return new RedirectResponse($this->nextUrl($post, $info));
    }

    public function delete(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.data.write');
        $this->assertCsrfToken($request);
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }

        $info = $this->tableInfo($table);
        if (!$info->isEditable()) {
            return $this->readOnlyRedirect($info);
        }

        $post = $request->getPostParams();

        try {
            $key = $this->keyFrom($info, $post);
            $affected = $this->connections->editor()->delete($info->name, $key);
        } catch (StudioException | QueryException $e) {
            $this->session->setFlash(self::FLASH_ERROR, $e->getMessage());

            return new RedirectResponse($this->gridUrl($info->name, []));
        }

        $this->session->setFlash(
            $affected === 0 ? self::FLASH_ERROR : self::FLASH_SUCCESS,
            $affected === 0
                ? sprintf('Nothing deleted: no row in "%s" matches that primary key.', $info->name)
                : sprintf('%d row%s deleted from "%s".', $affected, $affected === 1 ? '' : 's', $info->name)
        );

        // The page the row came from may now be empty; land on page 1.
        return new RedirectResponse($this->gridUrl($info->name, []));
    }

    // -------------------------------------------------------------------------
    // HTTP → BrowseRequest
    // -------------------------------------------------------------------------

    private function browseRequestFrom(string $table, ParameterBag $query): BrowseRequest
    {
        return BrowseRequest::fromHttp(
            $table,
            $query->getString('page'),
            $query->getString('perPage'),
            $query->getString('sort'),
            $query->getString('direction'),
            $this->filtersFrom($query),
            $query->getString('q') === '' ? null : $query->getString('q'),
        );
    }

    /**
     * Reads `filter[<column>][op]` / `filter[<column>][value]`. Column names are
     * not checked here: whereClause() validates them against the inspected
     * table, which is the only identifier allowlist.
     *
     * @return list<Filter>
     */
    private function filtersFrom(ParameterBag $query): array
    {
        $filters = [];
        foreach ($this->filterMap($query) as $column => $spec) {
            $filter = Filter::fromRequest($column, $spec['op'], $spec['value'] === '' ? null : $spec['value']);
            if ($filter !== null) {
                $filters[] = $filter;
            }
        }

        return $filters;
    }

    /**
     * @return array<string, array{op: string, value: string}>
     */
    private function filterMap(ParameterBag $bag): array
    {
        $raw = $bag->get('filter');
        if (!is_array($raw)) {
            return [];
        }

        $filter = [];
        foreach ($raw as $column => $spec) {
            if (!is_array($spec)) {
                continue;
            }
            $op = (string) ($spec['op'] ?? '');
            if ($op === '') {
                // An empty operator means "no filter on this column"; the grid
                // posts one fieldset per column, so blanks are the norm.
                continue;
            }

            $filter[(string) $column] = [
                'op' => $op,
                'value' => (string) ($spec['value'] ?? ''),
            ];
        }

        return $filter;
    }

    // -------------------------------------------------------------------------
    // RowPage → template data. Values that would need a method call in the
    // template are computed here: the engine restricts template method calls.
    // -------------------------------------------------------------------------

    private function gridData(TableInfo $info, RowPage $page, ParameterBag $query): array
    {
        $state = $this->gridState($query, $page);

        $columns = [];
        foreach ($info->columns as $column) {
            $sorted = $state['sort'] === $column->name ? $state['direction'] : '';
            $columns[] = [
                'name' => $column->name,
                'type' => $column->typeLabel(),
                'isKey' => in_array($column->name, $info->primaryKey, true),
                'sorted' => $sorted,
                'sortUrl' => $this->gridUrl($info->name, [
                    'sort' => $column->name,
                    'direction' => $sorted === 'asc' ? 'desc' : 'asc',
                    'perPage' => $state['perPage'],
                    'filter' => $state['filter'],
                    'q' => $state['q'],
                ]),
            ];
        }

        $rows = [];
        foreach ($page->rows as $row) {
            $cells = [];
            foreach ($info->columns as $column) {
                $rendered = $this->renderer->render($row[$column->name] ?? null, $column);
                $cells[] = [
                    // ValueRenderer escaped the data; the markup around it is
                    // Studio's own, so it is handed over as trusted output.
                    'html' => new RawHtml($rendered['html']),
                    'long' => $rendered['long'],
                ];
            }

            $key = $this->rowKey($info, $row);
            $rows[] = [
                'cells' => $cells,
                'key' => $key ?? [],
                'canEdit' => $key !== null,
                'keyJson' => $key === null ? '' : json_encode($key, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR),
                'viewUrl' => $key === null ? '' : $this->stateUrl('studio.show', $info->name, ['pk' => $key] + $state),
                'editUrl' => $key === null ? '' : $this->stateUrl('studio.edit', $info->name, ['pk' => $key] + $state),
            ];
        }

        $appliedFilters = [];
        foreach ($page->appliedFilters as $filter) {
            $appliedFilters[] = [
                'column' => $filter->column,
                'operator' => $filter->operator->label(),
                'value' => $filter->value ?? '',
            ];
        }
        if ($state['q'] !== '') {
            $appliedFilters[] = ['column' => 'all text columns', 'operator' => 'contains', 'value' => $state['q']];
        }

        $filterInputs = [];
        foreach ($info->columns as $column) {
            $filterInputs[] = [
                'column' => $column->name,
                'type' => $column->typeLabel(),
                'op' => $state['filter'][$column->name]['op'] ?? '',
                'value' => $state['filter'][$column->name]['value'] ?? '',
                'boolean' => $column->logicalType === LogicalType::Bool,
                'options' => $this->operatorOptionsFor($column),
                'choices' => $column->allowedValues(),
            ];
        }

        return [
            'pageTitle' => $info->name,
            'tableName' => $info->name,
            'primaryKey' => $info->primaryKey,
            'columnsUrl' => $this->router->route('studio.schema.alter_form', ['table' => $info->name]),
            'browseUrl' => $this->router->route('studio.browse', ['table' => $info->name]),
            'editable' => $info->isEditable(),
            'columns' => $columns,
            'rows' => $rows,
            'total' => $page->total,
            'page' => $page->page,
            'perPage' => $page->perPage,
            'lastPage' => $page->lastPage,
            'showingFrom' => $page->total === 0 ? 0 : (($page->page - 1) * $page->perPage) + 1,
            'showingTo' => min($page->total, $page->page * $page->perPage),
            'state' => $state,
            'filterInputs' => $filterInputs,
            'appliedFilters' => $appliedFilters,
            'clearFiltersUrl' => $this->gridUrl($info->name, ['q' => $state['q'], 'perPage' => $state['perPage'], 'sort' => $state['sort'], 'direction' => $state['direction']]),
            'clearSearchUrl' => $this->gridUrl($info->name, ['perPage' => $state['perPage'], 'sort' => $state['sort'], 'direction' => $state['direction'], 'filter' => $state['filter']]),
            'exportCsvUrl' => $this->stateUrl('studio.export', $info->name, ['format' => 'csv'] + $state),
            'exportJsonUrl' => $this->stateUrl('studio.export', $info->name, ['format' => 'json'] + $state),
            'bulkDeleteUrl' => $this->router->route('studio.delete_many', ['table' => $info->name]),
            'maxBulkDelete' => 100,
            'currentUrl' => $this->gridUrl($info->name, $state),
            'createUrl' => $this->router->route('studio.create', ['table' => $info->name]),
            'generateUrl' => $this->router->route('studio.generate_samples', ['table' => $info->name]),
            'maxSampleRows' => SampleDataGenerator::MAX_ROWS,
            'importUrl' => $this->router->route('studio.import', ['table' => $info->name]),
            'maxImportRows' => TabularDataImporter::MAX_ROWS,
            'maxSqlStatements' => SqlScriptImporter::MAX_STATEMENTS,
            'canRunSql' => in_array('database.query', $this->gate->permissions(), true),
            'importHistory' => $this->imports->importHistory($info->name),
            'importReport' => $this->imports->latestImportReport($info->name),
            'deleteUrl' => $this->router->route('studio.delete', ['table' => $info->name]),
            'pager' => [
                'first' => $this->gridUrl($info->name, ['page' => 1] + $state),
                'previous' => $this->gridUrl($info->name, ['page' => max(1, $page->page - 1)] + $state),
                'next' => $this->gridUrl($info->name, ['page' => min($page->lastPage, $page->page + 1)] + $state),
                'last' => $this->gridUrl($info->name, ['page' => $page->lastPage] + $state),
            ],
        ];
    }

    /**
     * The grid state as strings ready to be echoed back into links and hidden
     * inputs. Pagination and sorting come from the executed page — so the
     * clamped values are what the next request will be sent — and only the
     * five known keys are kept, so nothing arbitrary travels through a URL.
     *
     * @return array<string, mixed>
     */
    private function gridState(ParameterBag $bag, RowPage $page): array
    {
        return [
            'page' => (string) $page->page,
            'perPage' => (string) $page->perPage,
            'sort' => $page->sortColumn ?? '',
            'direction' => $page->sortColumn === null ? '' : ($page->sortDirection === SortDirection::Desc ? 'desc' : 'asc'),
            'filter' => $this->filterMap($bag),
            'q' => $bag->getString('q'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function queryState(ParameterBag $bag): array
    {
        $direction = strtolower($bag->getString('direction'));

        return [
            'page' => $bag->getString('page'),
            'perPage' => $bag->getString('perPage'),
            'sort' => $bag->getString('sort'),
            'direction' => in_array($direction, ['asc', 'desc'], true) ? $direction : '',
            'filter' => $this->filterMap($bag),
            'q' => $bag->getString('q'),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function operatorOptions(): array
    {
        $options = [];
        foreach (FilterOperator::cases() as $operator) {
            $options[] = ['value' => $operator->value, 'label' => $operator->label()];
        }

        return $options;
    }

    /** @return list<array{value: string, label: string}> */
    private function operatorOptionsFor(ColumnInfo $column): array
    {
        $textual = in_array($column->logicalType, [LogicalType::String, LogicalType::Text, LogicalType::Json, LogicalType::Unknown], true);
        return array_values(array_filter(
            $this->operatorOptions(),
            fn (array $option): bool => $textual || !in_array($option['value'], [
                FilterOperator::Contains->value,
                FilterOperator::StartsWith->value,
                FilterOperator::EndsWith->value,
            ], true),
        ));
    }

    // -------------------------------------------------------------------------
    // Schema and rows
    /** @return array<string, mixed> */
    private function createFormData(TableInfo $info, array $values = [], ?string $error = null): array
    {
        return [
            'pageTitle' => 'New row · ' . $info->name,
            'mode' => 'create',
            'tableName' => $info->name,
            'primaryKey' => $info->primaryKey,
            'fields' => $this->fieldSpecFactory->fieldSpecs($info, $values, true),
            'action' => $this->router->route('studio.store', ['table' => $info->name]),
            'cancelUrl' => $this->gridUrl($info->name, []),
            'nextUrl' => $this->gridUrl($info->name, []),
            'keyValues' => [],
            'formAction' => 'Create row',
            'formError' => $error ?? '',
        ];
    }

    /** @return array<string, string> */
    private function submittedFormValues(TableInfo $info, ParameterBag $post): array
    {
        $values = [];
        foreach ($info->columns as $column) {
            if ($column->isBinary() || $column->autoIncrement || !$post->has($column->name)) {
                continue;
            }

            $raw = $post->get($column->name);
            if ($column->multipleChoice && is_array($raw)) {
                if (array_filter($raw, static fn(mixed $value): bool => !is_string($value)) === []) {
                    $values[$column->name] = $column->multipleChoiceJson
                        ? json_encode(array_values($raw), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                        : implode(',', $raw);
                }
                continue;
            }
            if (is_scalar($raw)) {
                $values[$column->name] = $this->postedValue($column, (string) $raw);
            }
        }

        return $values;
    }






/**
     * Primary key of a grid row as form-ready strings. Nulls are refused: a
     * NULL key component cannot identify one row.
     *
     * @param array<string, mixed> $row
     * @return array<string, string>|null
     */
    private function rowKey(TableInfo $info, array $row): ?array
    {
        if (!$info->isEditable()) {
            return null;
        }

        $key = [];
        foreach ($info->primaryKey as $name) {
            $value = $row[$name] ?? null;
            if ($value === null) {
                return null;
            }
            $key[$name] = $this->renderer->formValue($value, $info->column($name));
        }

        return $key;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function exportRow(TableInfo $info, array $row): array
    {
        $values = [];
        foreach ($info->columns as $column) {
            $value = $row[$column->name] ?? null;
            if ($column->isBinary()) {
                $values[$column->name] = $value === null ? null : sprintf('[binary %d bytes]', (int) $value);
            } elseif ($value === null) {
                $values[$column->name] = null;
            } elseif ($column->logicalType === LogicalType::Json && is_string($value)) {
                $decoded = json_decode($value);
                $values[$column->name] = json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
            } elseif ($column->logicalType === LogicalType::Bool) {
                $values[$column->name] = in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
            } elseif ($column->logicalType === LogicalType::Int && is_numeric($value)) {
                $integer = filter_var((string) $value, FILTER_VALIDATE_INT);
                $values[$column->name] = $integer === false ? (string) $value : $integer;
            } else {
                $values[$column->name] = $value;
            }
        }
        return $values;
    }

    /**
     * Single row by equality on every primary key column — the grid reader is
     * the only place that knows how to build a safe WHERE.
     *
     * @param array<string, string|null> $key
     * @return array<string, mixed>|null
     */
    private function findRow(TableInfo $info, array $key): ?array
    {
        $filters = [];
        foreach ($info->primaryKey as $name) {
            $filters[] = new Filter($name, FilterOperator::Equals, $key[$name] ?? '');
        }

        $page = $this->connections->browser()->browse(new BrowseRequest($info->name, 1, 1, null, SortDirection::Asc, $filters));

        return $page->rows[0] ?? null;
    }

    /**
     * Only posted columns are written, and only those the table exposes as
     * editable. An empty field means SQL NULL — except on a column that
     * cannot be NULL and has a default, where it means "let the engine apply
     * the default", so the column is left out of the statement entirely.
     *
     * @return array<string, string|null>
     */
    private function postedValues(TableInfo $info, ParameterBag $post, bool $creating): array
    {
        $values = [];
        foreach ($info->columns as $column) {
            $isKey = in_array($column->name, $info->primaryKey, true);
            if ($column->isBinary() || (!$creating && $isKey)) {
                continue;
            }

            if ($column->multipleChoice) {
                $selected = $post->getArray($column->name);
                foreach ($selected as $choice) {
                    if (!is_string($choice)) {
                        throw InvalidBrowseRequestException::create(sprintf(
                            'Column "%s" contains an invalid selected choice.',
                            $column->name,
                        ));
                    }
                }
                $values[$column->name] = $column->multipleChoiceJson
                    ? json_encode(array_values($selected), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                    : implode(',', $selected);
                continue;
            }

            if (!$post->has($column->name)) {
                continue;
            }

            $raw = $post->getString($column->name);
            if ($raw !== '') {
                $values[$column->name] = $this->postedValue($column, $raw);
                continue;
            }

            if ($column->nullable) {
                $values[$column->name] = null;
                continue;
            }

            if ($column->autoIncrement || $column->defaultValue !== null) {
                continue; // the engine fills it
            }

            throw InvalidBrowseRequestException::create(sprintf('Column "%s" requires a value.', $column->name));
        }

        return $values;
    }

    /**
     * A datetime-local field submits "2026-11-02T10:00:00". The engines spell
     * the separator with a space, and SQLite stores the text exactly as given,
     * so the T is turned back before the value reaches the write.
     */
    private function postedValue(ColumnInfo $column, string $value): string
    {
        if ($column->logicalType === LogicalType::DateTime
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $value) === 1) {
            return str_replace('T', ' ', $value);
        }

        return $value;
    }


    /**
     * @return array<string, string|null>
     */
    private function keyFrom(TableInfo $info, ParameterBag $bag): array
    {
        $raw = $bag->get('pk');
        if (!is_array($raw) || count($raw) !== count($info->primaryKey)) {
            throw new StudioException(sprintf(
                'Table "%s" needs every primary key value as pk[<column>].',
                StudioException::safeLabel($info->name)
            ));
        }

        $key = [];
        foreach ($info->primaryKey as $name) {
            if (!array_key_exists($name, $raw) || !is_string($raw[$name])) {
                throw InvalidBrowseRequestException::create(sprintf(
                    'Primary key column "%s" must have one scalar form value.',
                    $name
                ));
            }
            $key[$name] = $raw[$name];
        }

        return $key;
    }

    /**
     * Where a successful write goes back to. The form carries the grid URL it
     * came from; anything that is not a grid URL of this very table is ignored.
     */
    private function nextUrl(ParameterBag $post, TableInfo $info): string
    {
        $next = $post->getString('next');

        if ($next !== '' && str_starts_with($next, $this->router->route('studio.browse', ['table' => $info->name]))) {
            return $next;
        }

        return $this->gridUrl($info->name, []);
    }
}
