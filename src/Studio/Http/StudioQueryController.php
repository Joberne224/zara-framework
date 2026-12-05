<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use InvalidArgumentException;
use Zara\Core\Config\Env;
use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\Query\QueryBuilder;
use Zara\Database\Query\Internal\SortDirection;
use Zara\Studio\Database\Console\DatabaseConsoleManager;
use Zara\Studio\Database\Console\ConsoleHistory;
use Zara\Studio\Database\Console\ConsoleHistoryEntry;
use Zara\Studio\Database\Console\DestructiveQueryAssessment;
use Zara\Studio\Database\Console\DestructiveQueryDetector;
use Zara\Studio\Database\Console\StatementScopeValidator;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\View\Interfaces\ViewInterface;

/** Runs developer-authored SQL against the active Studio connection. */
final class StudioQueryController
{
    private const FLASH_QUERY_STATE = 'studio.query.state';
    private const DEFAULT_MAX_QUERY_BYTES = 65536;
    private const DEFAULT_MAX_DISPLAY_ROWS = 200;
    private const DEFAULT_MAX_DISPLAY_CELL_BYTES = 20000;
    private const DEFAULT_HISTORY_PAGE = 1;
    private const DEFAULT_HISTORY_PER_PAGE = 20;

    private readonly int $maxQueryBytes;
    private readonly int $maxDisplayRows;
    private readonly int $maxDisplayCellBytes;

    /**
     * Stateless database-scope analyser for the console's arbitrary SQL.
     * Lazily built so the controller's constructor signature (and the
     * container wiring that feeds it) stays untouched.
     */
    private ?StatementScopeValidator $scopeValidator = null;

    private function scopeValidator(): StatementScopeValidator
    {
        return $this->scopeValidator ??= new StatementScopeValidator();
    }

    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioConnectionManager $connections,
        private readonly DatabaseConsoleManager $consoleManager,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
        private readonly DestructiveQueryDetector $destructiveQueries,
    ) {
        $this->maxQueryBytes = self::environmentLimit('STUDIO_MAX_QUERY_BYTES', self::DEFAULT_MAX_QUERY_BYTES);
        $this->maxDisplayRows = self::environmentLimit('STUDIO_MAX_DISPLAY_ROWS', self::DEFAULT_MAX_DISPLAY_ROWS);
        $this->maxDisplayCellBytes = self::environmentLimit(
            'STUDIO_MAX_DISPLAY_CELL_BYTES',
            self::DEFAULT_MAX_DISPLAY_CELL_BYTES,
        );
    }

    public function index(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.query');

        $state = $this->session->getFlash(self::FLASH_QUERY_STATE, []);
        if (!is_array($state)) {
            $state = [];
        }

        // Get server-side query history with pagination, search, filters and sort.
        $history = [];
        $historyPage = [
            'entries' => [],
            'total' => 0,
            'page' => self::DEFAULT_HISTORY_PAGE,
            'perPage' => self::DEFAULT_HISTORY_PER_PAGE,
            'pageCount' => 0,
            'filters' => [
                'search' => '',
                'operation' => '',
                'status' => 'all',
                'from' => null,
                'to' => null,
                'sort' => 'date',
                'dir' => 'desc',
            ],
        ];
        $inTransaction = false;
        if ($this->consoleManager->hasConsole()) {
            try {
                $console = $this->consoleManager->getConsole();
                $historyPage = $this->paginateHistory($console->getHistory(), $request);
                $history = $historyPage['entries'];
                $inTransaction = $console->getQueryExecutor()->isInTransaction();
            } catch (\Throwable) {
                // Ignore errors when getting history
            }
        }

        return $this->render(
            is_string($state['sql'] ?? null) ? $state['sql'] : '',
            is_string($state['error'] ?? null) ? $state['error'] : '',
            is_array($state['result'] ?? null) ? $state['result'] : [],
            $history,
            $historyPage,
            $inTransaction,
        );
    }

    public function run(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.query');

        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }

        if ($request->getPostParams()->getString('mode') === 'builder') {
            return $this->runVisualBuilder($request);
        }

        $sql = trim($request->getPostParams()->getString('sql'));
        if ($sql === '') {
            return $this->redirectWithQueryState('', 'Enter a SQL statement to run.');
        }
        if (strlen($sql) > $this->maxQueryBytes) {
            return $this->redirectWithQueryState('', sprintf(
                "The SQL statement exceeds Studio's configured limit of %d bytes.",
                $this->maxQueryBytes,
            ));
        }
        $profile = $this->connections->profile();
        if ($profile === null) {
            return $this->redirectWithQueryState($sql, 'Connect to a database before running a query.');
        }
        $driver = $profile['driver'] ?? '';
        $databaseName = $profile['database'] ?? '';

        $statements = $this->splitStatements($sql, $driver);
        if ($statements === []) {
            return $this->redirectWithQueryState($sql, 'Enter a SQL statement to run.');
        }

        // Database-scope validation, before the destructive gate and before any
        // execution: the console runs arbitrary statements with the connected
        // account's privileges, which often hold server-wide grants. A
        // statement reaching outside the connected database is refused outright,
        // so a refused batch has no effect on any database.
        $scopeViolation = $this->scopeViolation(
            $statements,
            $driver,
            trim($profile['database'] ?? ''),
            $this->knownDatabases($driver),
        );
        if ($scopeViolation !== null) {
            return $this->redirectWithQueryState($sql, $scopeViolation);
        }

        // Proportionate confirmation for destructive statements. The modal in
        // the browser is only an UX layer: this check re-runs on every POST, so
        // a request that skips it (scripted client, JS disabled) never executes
        // a destructive statement unconfirmed. Read-only and low-risk
        // statements (SELECT, INSERT, CREATE) run without extra friction.
        $blocking = $this->destructiveAssessments($statements, $driver);
        if ($blocking !== []) {
            $requiredToken = $this->destructiveConfirmToken($blocking);
            if (trim($request->getPostParams()->getString('confirmation')) !== $requiredToken) {
                return $this->redirectWithQueryState($sql, $this->destructiveNotice($blocking, $requiredToken));
            }
        }

        $startedAt = hrtime(true);
        $operationType = null;
        try {
            $database = $this->connections->database();
            $rowCount = 0;
            $affectedRows = 0;
            $resultSets = [];

            foreach ($statements as $statement) {
                if (!$this->returnsRows($statement, $driver)) {
                    $affectedRows += $database->execute($statement);
                    continue;
                }

                $rows = $database->query($statement);
                $totalRows = count($rows);
                $rowCount += $totalRows;
                $displayRows = array_slice($rows, 0, $this->maxDisplayRows);
                $columns = $displayRows === [] ? [] : array_keys($displayRows[0]);
                $cells = array_map(
                    fn (array $row): array => array_map(
                        fn (mixed $value): string => $this->formatValue($value),
                        array_values($row),
                    ),
                    $displayRows,
                );
                $resultSets[] = [
                    'columns' => $columns,
                    'rows' => $cells,
                    'row_count' => $totalRows,
                    'truncated' => $totalRows > $this->maxDisplayRows,
                ];
            }

            $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

            // Save to server-side history
            $this->saveToHistory($sql, $profile, $elapsedMs, $rowCount, $affectedRows, true, '', $operationType);

            if (count($statements) === 1) {
                $resultSet = $resultSets[0] ?? [
                    'columns' => [],
                    'rows' => [],
                    'truncated' => false,
                ];

                if ($resultSets !== []) {
                    return $this->redirectWithQueryState($sql, '', [
                        'summary' => sprintf(
                            'Query completed · %d row%s · %.2f ms.',
                            $rowCount,
                            $rowCount === 1 ? '' : 's',
                            $elapsedMs,
                        ),
                        ...$resultSet,
                    ]);
                }

                return $this->redirectWithQueryState($sql, '', [
                    'summary' => sprintf(
                        'Statement completed · %d row%s affected · %.2f ms.',
                        $affectedRows,
                        $affectedRows === 1 ? '' : 's',
                        $elapsedMs,
                    ),
                    ...$resultSet,
                ]);
            }

            return $this->redirectWithQueryState($sql, '', [
                'summary' => sprintf(
                    'Script completed · %d statements · %d row%s returned · %d row%s affected · %.2f ms.',
                    count($statements),
                    $rowCount,
                    $rowCount === 1 ? '' : 's',
                    $affectedRows,
                    $affectedRows === 1 ? '' : 's',
                    $elapsedMs,
                ),
                'result_sets' => $resultSets,
            ]);
        } catch (\Throwable $exception) {
            $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;
            $errorMessage = $exception->getMessage();

            // Save failed query to history
            $this->saveToHistory($sql, $profile, $elapsedMs, 0, 0, false, $errorMessage, $operationType);

            return $this->redirectWithQueryState($sql, $errorMessage);
        }
    }

    /**
     * Begin a database transaction.
     */
    public function beginTransaction(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.query');

        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }

        if (!$this->consoleManager->hasConsole()) {
            return $this->redirectWithError('Connect to a database before starting a transaction.');
        }

        try {
            $console = $this->consoleManager->getConsole();
            $executor = $console->getQueryExecutor();

            if ($executor->isInTransaction()) {
                return $this->redirectWithError('A transaction is already in progress.');
            }

            if ($executor->beginTransaction()) {
                $this->connections->markConsoleTransactionOpen();
                $this->session->setFlash(
                    'studio.info',
                    'A console transaction lives only for the request that opened it: when the request ends it is rolled back, and statements run in later requests are committed on their own.'
                );

                return $this->redirectWithSuccess('Transaction started.');
            }

            return $this->redirectWithError('Failed to start transaction.');
        } catch (\Throwable $e) {
            return $this->redirectWithError('Error: ' . $e->getMessage());
        }
    }

    /**
     * Commit the current transaction.
     */
    public function commitTransaction(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.query');

        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }

        if (!$this->consoleManager->hasConsole()) {
            return $this->redirectWithError('Connect to a database.');
        }

        try {
            $console = $this->consoleManager->getConsole();
            $executor = $console->getQueryExecutor();

            if (!$executor->isInTransaction()) {
                return $this->redirectWithError('No transaction in progress.');
            }

            if ($executor->commit()) {
                $this->connections->markConsoleTransactionClosed();

                return $this->redirectWithSuccess('Transaction committed.');
            }

            return $this->redirectWithError('Failed to commit transaction.');
        } catch (\Throwable $e) {
            return $this->redirectWithError('Error: ' . $e->getMessage());
        }
    }

    /**
     * Rollback the current transaction.
     */
    public function rollbackTransaction(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.query');

        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }

        if (!$this->consoleManager->hasConsole()) {
            return $this->redirectWithError('Connect to a database.');
        }

        try {
            $console = $this->consoleManager->getConsole();
            $executor = $console->getQueryExecutor();

            if (!$executor->isInTransaction()) {
                return $this->redirectWithError('No transaction in progress.');
            }

            if ($executor->rollback()) {
                $this->connections->markConsoleTransactionClosed();

                return $this->redirectWithSuccess('Transaction rolled back.');
            }

            return $this->redirectWithError('Failed to rollback transaction.');
        } catch (\Throwable $e) {
            return $this->redirectWithError('Error: ' . $e->getMessage());
        }
    }

    /**
     * Clear the session query history.
     */
    public function clearHistory(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.query');

        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }

        try {
            if (!$this->consoleManager->hasConsole()) {
                return $this->redirectWithError('Connect to a database before clearing the history.');
            }

            $this->consoleManager->getConsole()->getHistory()->clear();

            return $this->redirectWithSuccess('Query history cleared.');
        } catch (\Throwable $e) {
            return $this->redirectWithError('Error: ' . $e->getMessage());
        }
    }

    /**
     * Redirect with error message.
     */
    private function redirectWithError(string $error): ResponseInterface
    {
        $this->session->setFlash('studio.error', $error);
        return new \Zara\Core\Http\RedirectResponse($this->router->route('studio.queries'), 303);
    }

    /**
     * Redirect with success message.
     */
    private function redirectWithSuccess(string $message): ResponseInterface
    {
        $this->session->setFlash('studio.success', $message);
        return new \Zara\Core\Http\RedirectResponse($this->router->route('studio.queries'), 303);
    }

    private function runVisualBuilder(RequestInterface $request): ResponseInterface
    {
        $post = $request->getPostParams();
        $table = trim($post->getString('table'));
        $sql = '';
        try {
            $schema = $this->connections->inspector();
            if ($table === '' || !$schema->hasTable($table)) {
                throw new InvalidArgumentException('Choose a valid base table.');
            }
            $info = $schema->inspectTable($table);
            $validColumns = array_fill_keys(array_map(static fn ($column): string => $column->name, $info->columns), true);
            $columns = array_values(array_filter($post->getArray('columns'), 'is_string'));
            $query = QueryBuilder::table($this->connections->database(), $table);
            $knownColumns = [$table => $validColumns];

            foreach ($post->getArray('joins') as $join) {
                if (!is_array($join)) {
                    continue;
                }
                $joinTable = (string) ($join['table'] ?? '');
                $left = (string) ($join['left'] ?? '');
                $right = (string) ($join['right'] ?? '');
                if ($joinTable === '' || !$schema->hasTable($joinTable)) {
                    continue;
                }
                $joinInfo = $schema->inspectTable($joinTable);
                $joinColumns = array_fill_keys(array_map(static fn ($column): string => $column->name, $joinInfo->columns), true);
                [$leftTable, $leftColumn] = array_pad(explode('.', $left, 2), 2, '');
                [$rightTable, $rightColumn] = array_pad(explode('.', $right, 2), 2, '');
                $tablesByName = $knownColumns;
                $tablesByName[$joinTable] = $joinColumns;
                if (!isset($tablesByName[$leftTable][$leftColumn])
                    || !isset($tablesByName[$rightTable][$rightColumn])) {
                    throw new InvalidArgumentException('A join column is invalid.');
                }
                $knownColumns[$joinTable] = $joinColumns;
                $method = ($join['type'] ?? '') === 'left' ? 'leftJoin' : 'join';
                $query = $query->{$method}($joinTable, $left, '=', $right);
            }

            if ($columns !== []) {
                foreach ($columns as $column) {
                    [$columnTable, $columnName] = array_pad(explode('.', $column, 2), 2, '');
                    if ($columnName === '') {
                        $columnName = $column;
                        $columnTable = $table;
                    }
                    if (!isset($knownColumns[$columnTable][$columnName])) {
                        throw new InvalidArgumentException('A selected column is not part of the chosen tables.');
                    }
                }
                $query = $query->select(...$columns);
            }

            foreach ($post->getArray('filters') as $filter) {
                if (!is_array($filter)) {
                    continue;
                }
                $column = (string) ($filter['column'] ?? '');
                if (!$this->isKnownBuilderColumn($column, $table, $knownColumns) || trim((string) ($filter['value'] ?? '')) === '') {
                    continue;
                }
                $operator = strtoupper((string) ($filter['operator'] ?? '='));
                if (!in_array($operator, ['=', '!=', '<>', '>', '>=', '<', '<=', 'LIKE'], true)) {
                    throw new InvalidArgumentException('Choose a supported WHERE operator.');
                }
                $query = $query->where($column, $operator, (string) $filter['value']);
            }

            $groups = array_values(array_filter($post->getArray('groups'), 'is_string'));
            foreach ($groups as $group) {
                if (!$this->isKnownBuilderColumn($group, $table, $knownColumns)) {
                    throw new InvalidArgumentException('A GROUP BY column is invalid.');
                }
            }
            if ($groups !== []) {
                $query = $query->groupBy(...$groups);
            }
            $order = (string) ($post->get('order', ''));
            if ($order !== '') {
                if (!$this->isKnownBuilderColumn($order, $table, $knownColumns)) {
                    throw new InvalidArgumentException('An ORDER BY column is invalid.');
                }
                $direction = $post->getString('direction') === 'desc' ? SortDirection::Desc : SortDirection::Asc;
                $query = $query->orderBy($order, $direction);
            }
            $limit = max(1, min(500, $post->getInt('limit', 100)));
            $query = $query->limit($limit);
            $sql = $query->toSql();
            $startedAt = hrtime(true);
            $rows = $query->get();
            $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;
            $rows = array_slice($rows, 0, $this->maxDisplayRows);
            $columns = $rows === [] ? [] : array_keys($rows[0]);
            $cells = array_map(fn (array $row): array => array_map(fn (mixed $value): string => $this->formatValue($value), array_values($row)), $rows);

            // Save visual builder query to history
            $profile = $this->connections->profile();
            if ($profile !== null) {
                $this->saveToHistory($sql, $profile, $elapsedMs, count($rows), 0, true, '', 'SELECT');
            }

            return $this->redirectWithQueryState($sql, '', [
                'summary' => sprintf('QueryBuilder · %d row%s · %.2f ms.', count($rows), count($rows) === 1 ? '' : 's', $elapsedMs),
                'columns' => $columns,
                'rows' => $cells,
                'truncated' => count($rows) >= $limit || count($rows) >= $this->maxDisplayRows,
            ]);
        } catch (\Throwable $exception) {
            $profile = $this->connections->profile();
            if ($profile !== null && $sql !== '') {
                $elapsedMs = 0.0;
                $this->saveToHistory($sql, $profile, $elapsedMs, 0, 0, false, $exception->getMessage());
            }
            return $this->redirectWithQueryState('', $exception->getMessage());
        }
    }

    /** @param array<string, mixed> $result */
    private function redirectWithQueryState(string $sql, string $error = '', array $result = []): ResponseInterface
    {
        $this->session->setFlash(self::FLASH_QUERY_STATE, [
            'sql' => $sql,
            'error' => $error,
            'result' => $result,
        ]);

        return new \Zara\Core\Http\RedirectResponse($this->router->route('studio.queries'), 303);
    }

    /**
     * The reason of the first statement that reaches outside the connected
     * database, or null when the whole batch is in scope. Statements arrive
     * already split by splitStatements() — one per entry, exactly the
     * single-statement input StatementScopeValidator documents.
     *
     * @param list<string> $statements
     * @param list<string> $knownDatabases
     */
    private function scopeViolation(
        array $statements,
        string $driver,
        string $currentDatabase,
        array $knownDatabases,
    ): ?string {
        foreach ($statements as $statement) {
            $assessment = $this->scopeValidator()->analyze($statement, $driver, $currentDatabase, $knownDatabases);
            if ($assessment->violatesScope()) {
                return $assessment->reason();
            }
        }

        return null;
    }

    /**
     * Databases the connected server exposes, so the scope validator can
     * recognise references to another database. SQLite connects to a single
     * file: no catalogue exists. When the catalogue cannot be read (missing
     * privileges, server error), an empty list degrades the validator to its
     * keyword rules only (USE / ATTACH / database-level DDL) — its documented
     * degraded mode, chosen over refusing every statement defensively.
     *
     * @return list<string>
     */
    private function knownDatabases(string $driver): array
    {
        if ($driver === 'sqlite') {
            return [];
        }

        try {
            $rows = $driver === 'mysql'
                ? $this->connections->database()->query('SHOW DATABASES')
                : $this->connections->database()->query(
                    'SELECT datname FROM pg_database WHERE datallowconn AND NOT datistemplate'
                );
        } catch (\Throwable) {
            return [];
        }

        $names = [];
        foreach ($rows as $row) {
            $name = is_array($row) ? reset($row) : null;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Analyse every statement and keep the ones whose risk level makes a
     * confirmation mandatory (high or critical). A detector failure is treated
     * as an unknown, potentially destructive statement rather than bypassing
     * the gate.
     *
     * @param list<string> $statements
     * @return list<DestructiveQueryAssessment>
     */
    private function destructiveAssessments(array $statements, string $driver): array
    {
        $blocking = [];
        foreach ($statements as $statement) {
            try {
                $assessment = $this->destructiveQueries->analyze($statement, $driver);
            } catch (\Throwable) {
                $assessment = new DestructiveQueryAssessment(
                    DestructiveQueryAssessment::OP_OTHER,
                    DestructiveQueryAssessment::RISK_HIGH,
                    description: 'The statement could not be analysed automatically.',
                );
            }
            if (in_array($assessment->risk, [DestructiveQueryAssessment::RISK_HIGH, DestructiveQueryAssessment::RISK_CRITICAL], true)) {
                $blocking[] = $assessment;
            }
        }

        return $blocking;
    }

    /**
     * The exact word the operator must type to proceed: the detected operation
     * keyword when a single kind of destructive statement is involved
     * ("DROP", "DELETE"...), "CONFIRM" when several are mixed, so the
     * challenge always names what is about to run.
     *
     * @param list<DestructiveQueryAssessment> $blocking
     */
    private function destructiveConfirmToken(array $blocking): string
    {
        $operations = array_values(array_unique(array_map(
            static fn (DestructiveQueryAssessment $assessment): string => strtoupper($assessment->operation),
            $blocking,
        )));

        return count($operations) === 1 ? $operations[0] : 'CONFIRM';
    }

    /**
     * Human-readable notice explaining what was detected and how to confirm.
     *
     * @param list<DestructiveQueryAssessment> $blocking
     */
    private function destructiveNotice(array $blocking, string $requiredToken): string
    {
        $consequences = implode(' ', array_map(
            static fn (DestructiveQueryAssessment $assessment): string => trim($assessment->description),
            $blocking,
        ));

        return sprintf(
            'Destructive operation detected. %s To run it, type "%s" in the confirmation field and run the query again.',
            $consequences,
            $requiredToken,
        );
    }

    /**
     * Paginate, filter and sort the server-side query history from request params.
     *
     * @return array{entries: list<array<string, mixed>>, total: int, page: int, perPage: int, pageCount: int, filters: array<string, mixed>}
     */
    private function paginateHistory(ConsoleHistory $history, RequestInterface $request): array
    {
        $query = $request->getQueryParams();
        $page = (int) ($query->get('page') ?? self::DEFAULT_HISTORY_PAGE);
        if ($page < 1) {
            $page = self::DEFAULT_HISTORY_PAGE;
        }
        $perPage = (int) ($query->get('perPage') ?? self::DEFAULT_HISTORY_PER_PAGE);
        if ($perPage < 1 || $perPage > 100) {
            $perPage = self::DEFAULT_HISTORY_PER_PAGE;
        }

        $filters = [
            'search' => $query->get('search') ?? '',
            'operation' => $query->get('operation') ?? '',
            'status' => $query->get('status') ?? 'all',
            'from' => $query->get('from') ?? null,
            'to' => $query->get('to') ?? null,
            'sort' => $query->get('sort') ?? 'date',
            'dir' => $query->get('dir') ?? 'desc',
        ];

        $pageResult = $history->getPage($page, $perPage, $filters);
        if ($pageResult['total'] > 0 && $pageResult['pageCount'] > 0 && $page > $pageResult['pageCount']) {
            $pageResult = $history->getPage($pageResult['pageCount'], $perPage, $filters);
        }

        return [
            'entries' => array_map(
                fn (ConsoleHistoryEntry $entry) => $entry->toArray(),
                $pageResult['entries'],
            ),
            'total' => $pageResult['total'],
            'page' => $pageResult['page'],
            'perPage' => $pageResult['perPage'],
            'pageCount' => $pageResult['pageCount'],
            'filters' => $filters,
        ];
    }

    /** @param array<string, array<string, bool>> $knownColumns */
    private function isKnownBuilderColumn(string $column, string $baseTable, array $knownColumns): bool
    {
        [$table, $name] = array_pad(explode('.', $column, 2), 2, '');
        if ($name === '') {
            return isset($knownColumns[$baseTable][$column]);
        }

        return isset($knownColumns[$table][$name]);
    }

    /** @param array<string, mixed> $result @param list<array<string, mixed>> $history @param array<string, mixed> $historyPage */
    private function render(string $sql = '', string $error = '', array $result = [], array $history = [], array $historyPage = [], bool $inTransaction = false): ResponseInterface
    {
        $profile = $this->connections->displayProfile() ?? [];
        $flashInfo = $this->session->getFlash('studio.info', '');
        if ($this->connections->pullConsoleTransactionLost()) {
            $flashInfo = 'The console transaction opened earlier was rolled back when its request ended; statements run in later requests were committed on their own.';
        }
        $tables = [];
        $tableColumns = [];
        if ($profile !== []) {
            try {
                $schema = $this->connections->inspector();
                $tables = $schema->listTables();
                foreach ($tables as $table) {
                    $tableColumns[$table] = array_map(
                        static fn ($column): string => $column->name,
                        $schema->inspectTable($table)->columns,
                    );
                }
            } catch (\Throwable) {
                $tables = [];
                $tableColumns = [];
            }
        }

        return $this->view->render('studio/queries', [
            'activePage' => 'queries',
            'pageTitle' => 'SQL workspace · Studio',
            'sqlText' => $sql,
            'queryError' => $error,
            'queryResult' => $result,
            'queryHistory' => $history,
            'queryHistoryPage' => $historyPage,
            'inTransaction' => $inTransaction,
            'maxQueryBytes' => $this->maxQueryBytes,
            'maxDisplayRows' => $this->maxDisplayRows,
            'tables' => $tables,
            'tableColumns' => $tableColumns,
            'hasConnection' => $profile !== [],
            'activeConnection' => $profile,
            'flashError' => $this->session->getFlash('studio.error', ''),
            'flashSuccess' => $this->session->getFlash('studio.success', ''),
            'flashInfo' => $flashInfo,
            'signedIn' => true,
            'indexUrl' => $this->router->route('studio.index'),
            'connectionsUrl' => $this->router->route('studio.connections'),
            'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            'databaseCreateFormUrl' => $this->router->route('studio.database_admin.create_form'),
            'commandsUrl' => $this->router->route('studio.commands'),
            'queriesUrl' => $this->router->route('studio.queries'),
            'queryRunUrl' => $this->router->route('studio.queries.run'),
            'transactionBeginUrl' => $this->router->route('studio.queries.transaction.begin'),
            'transactionCommitUrl' => $this->router->route('studio.queries.transaction.commit'),
            'transactionRollbackUrl' => $this->router->route('studio.queries.transaction.rollback'),
            'historyClearUrl' => $this->router->route('studio.queries.history.clear'),
            'logoutUrl' => $this->router->route('studio.logout'),
            'csrfFieldName' => $this->csrf->getFieldName(),
            'csrfToken' => $this->csrf->getToken(),
        ])
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function returnsRows(string $sql, string $driver): bool
    {
        $length = strlen($sql);
        $position = 0;
        while ($position < $length) {
            if (ctype_space($sql[$position])) {
                $position++;
                continue;
            }
            if ($this->startsLineComment($sql, $position, $driver)
                || ($driver === 'mysql' && $sql[$position] === '#')) {
                $newline = strpos($sql, "\n", $position + ($sql[$position] === '#' ? 1 : 2));
                $position = $newline === false ? $length : $newline + 1;
                continue;
            }
            if ($sql[$position] === '/' && ($sql[$position + 1] ?? '') === '*') {
                $position = $this->skipBlockComment($sql, $position) + 1;
                continue;
            }
            break;
        }
        preg_match('/\A([a-z]+)/i', substr($sql, $position), $matches);

        return in_array(strtoupper($matches[1] ?? ''), [
            'SELECT', 'WITH', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'PRAGMA', 'VALUES', 'TABLE',
        ], true);
    }

    /** @return list<string> */
    private function splitStatements(string $sql, string $driver): array
    {
        $statements = [];
        $length = strlen($sql);
        $statementStart = 0;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($this->startsLineComment($sql, $i, $driver)) {
                $newline = strpos($sql, "\n", $i + 2);
                $i = $newline === false ? $length : $newline;
                continue;
            }
            if ($driver === 'mysql' && $char === '#') {
                $newline = strpos($sql, "\n", $i + 1);
                $i = $newline === false ? $length : $newline;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $i = $this->skipBlockComment($sql, $i);
                continue;
            }
            if ($driver === 'postgres' && $char === '$'
                && preg_match('/\G\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $tag, 0, $i) === 1) {
                $tagEnd = strpos($sql, $tag[0], $i + strlen($tag[0]));
                $i = $tagEnd === false ? $length : $tagEnd + strlen($tag[0]) - 1;
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`' || $char === '[') {
                $backslashEscapes = $driver === 'mysql'
                    || ($driver === 'postgres' && $char === "'" && $this->isPostgresEscapeString($sql, $i));
                $i = $this->skipQuotedValue($sql, $i, $char, $backslashEscapes);
                continue;
            }
            if ($char === ';') {
                if ($this->hasSqlInRange($sql, $statementStart, $i, $driver)) {
                    $statements[] = trim(substr($sql, $statementStart, $i - $statementStart));
                }
                $statementStart = $i + 1;
            }
        }

        if ($this->hasSqlInRange($sql, $statementStart, $length, $driver)) {
            $statements[] = trim(substr($sql, $statementStart));
        }

        return $statements;
    }

    private function isPostgresEscapeString(string $sql, int $quotePosition): bool
    {
        if ($quotePosition === 0 || strtolower($sql[$quotePosition - 1]) !== 'e') {
            return false;
        }

        $beforePrefix = $sql[$quotePosition - 2] ?? '';

        return $beforePrefix === '' || preg_match('/[A-Za-z0-9_]/', $beforePrefix) !== 1;
    }

    private function skipQuotedValue(string $sql, int $start, string $opening, bool $backslashEscapes): int
    {
        $closing = $opening === '[' ? ']' : $opening;
        $length = strlen($sql);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($backslashEscapes && $sql[$i] === '\\') {
                $i++;
                continue;
            }
            if ($sql[$i] !== $closing) {
                continue;
            }
            if (($sql[$i + 1] ?? '') === $closing) {
                $i++;
                continue;
            }

            return $i;
        }

        return $length;
    }

    private function skipBlockComment(string $sql, int $start): int
    {
        $length = strlen($sql);
        $depth = 1;

        for ($i = $start + 2; $i < $length - 1; $i++) {
            if ($sql[$i] === '/' && $sql[$i + 1] === '*') {
                $depth++;
                $i++;
            } elseif ($sql[$i] === '*' && $sql[$i + 1] === '/') {
                $depth--;
                $i++;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return $length;
    }

    private function hasSqlInRange(string $sql, int $position, int $end, string $driver): bool
    {
        for ($i = $position; $i < $end; $i++) {
            if (ctype_space($sql[$i])) {
                continue;
            }
            if ($this->startsLineComment($sql, $i, $driver)) {
                $newline = strpos($sql, "\n", $i + 2);
                $i = $newline === false ? $end : min($newline, $end);
                continue;
            }
            if ($driver === 'mysql' && $sql[$i] === '#') {
                $newline = strpos($sql, "\n", $i + 1);
                $i = $newline === false ? $end : min($newline, $end);
                continue;
            }
            if ($sql[$i] === '/' && ($sql[$i + 1] ?? '') === '*') {
                $i = $this->skipBlockComment($sql, $i);
                continue;
            }

            return true;
        }

        return false;
    }

    private function startsLineComment(string $sql, int $position, string $driver): bool
    {
        if (substr($sql, $position, 2) !== '--') {
            return false;
        }
        if ($driver !== 'mysql') {
            return true;
        }

        $next = $sql[$position + 2] ?? '';

        return $next === '' || ord($next) <= 32 || ord($next) === 127;
    }

    private function formatValue(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value)) {
            $text = (string) $value;
        } else {
            $text = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[unrenderable value]';
        }

        if (str_contains($text, "\0") || preg_match('//u', $text) !== 1) {
            return sprintf('[binary %d bytes]', strlen($text));
        }
        if (strlen($text) > $this->maxDisplayCellBytes) {
            return substr($text, 0, $this->maxDisplayCellBytes) . ' … [value truncated]';
        }

        return $text;
    }

    private static function environmentLimit(string $name, int $default): int
    {
        $value = Env::raw($name);
        if ($value === null) {
            return $default;
        }

        if (preg_match('/^[1-9]\d*$/D', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be a positive integer.', $name));
        }
        $limit = filter_var($value, FILTER_VALIDATE_INT);
        if ($limit === false) {
            throw new InvalidArgumentException(sprintf('%s must be a positive integer.', $name));
        }

        return $limit;
    }

    /**
     * Save a query execution to server-side history.
     *
     * @param string $sql The executed SQL
     * @param array<string, string> $profile Connection profile
     * @param float $executionTimeMs Execution time in milliseconds
     * @param int $rowCount Number of rows returned
     * @param int $affectedRows Number of rows affected
     * @param bool $success Whether the query succeeded
     * @param string $errorMessage Error message if failed
     * @param string|null $operationType Detected operation type (SELECT, INSERT, ...)
     */
    private function saveToHistory(
        string $sql,
        array $profile,
        float $executionTimeMs,
        int $rowCount,
        int $affectedRows,
        bool $success,
        string $errorMessage,
        ?string $operationType = null,
    ): void {
        try {
            if ($this->consoleManager->hasConsole()) {
                $console = $this->consoleManager->getConsole();
                $entry = ConsoleHistoryEntry::create(
                    query: $sql,
                    driver: $profile['driver'] ?? '',
                    database: $profile['database'] ?? '',
                    executionTimeMs: $executionTimeMs,
                    rowCount: $rowCount,
                    affectedRows: $affectedRows,
                    success: $success,
                    errorMessage: $errorMessage,
                    operationType: $operationType,
                );
                $console->getHistory()->save($entry);
            }
        } catch (\Throwable) {
            // Silently ignore history save errors
        }
    }
}
