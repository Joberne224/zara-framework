<?php

declare(strict_types=1);

namespace Zara\Database\Admin\Controller;

use Throwable;
use Zara\Auth\Interfaces\AuthenticationInterface;
use Zara\Authorization\Interfaces\AuthorizationInterface;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Http\Response;
use Zara\Core\Routing\Attributes\Get;
use Zara\Core\Routing\Attributes\Post;
use Zara\Core\Routing\Attributes\Route;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\Admin\AdminModule;
use Zara\Database\Admin\DatabaseAdminService;
use Zara\View\Interfaces\ViewInterface;

/** HTTP adapter for Zara's framework-shipped database administration module. */
#[Route(path: '/project/public/admin/database', name: 'zara.database_admin.')]
final class DatabaseAdminController
{
    public function __construct(
        private readonly DatabaseAdminService $databaseAdmin,
        private readonly AuthenticationInterface $authentication,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly AuthorizationInterface $authorization,
        private readonly ViewInterface $view,
    ) {
    }

    #[Get('/', name: 'index')]
    public function index(RequestInterface $request): ResponseInterface
    {
        if (($denied = $this->adminGuard()) !== null) {
            return $denied;
        }

        $overview = null;
        $columns = [];
        $selectedTable = '';
        $pageError = null;
        try {
            if (!$this->databaseAdmin->isSupported()) {
                $pageError = 'The first supported dialect for Zara Database Admin is MySQL.';
            } else {
                $query = $request->getQueryParams();
                $overview = $this->databaseAdmin->overview($query->getString('database') ?: null);
                $requestedTable = $query->getString('table');
                if ($requestedTable !== '') {
                    foreach ($overview['tables'] as $table) {
                        if (($table['table_name'] ?? null) === $requestedTable && ($table['table_type'] ?? null) === 'BASE TABLE') {
                            $selectedTable = $requestedTable;
                            $columns = $this->databaseAdmin->columns($overview['selectedDatabase'], $selectedTable);
                            break;
                        }
                    }
                }
            }
        } catch (\InvalidArgumentException $exception) {
            $pageError = $exception->getMessage();
            try {
                $overview = $this->databaseAdmin->overview();
            } catch (Throwable) {
                $overview = null;
            }
        } catch (Throwable) {
            $pageError = 'Unable to connect or insufficient SQL privileges to read metadata.';
        }

        $databaseLinks = [];
        $tableRows = [];
        if (is_array($overview)) {
            foreach ($overview['databaseNames'] as $databaseName) {
                $databaseLinks[] = [
                    'name' => $databaseName,
                    'url' => $this->router->route('zara.database_admin.index', ['database' => $databaseName]),
                    'selected' => $databaseName === $overview['selectedDatabase'],
                    'active' => $databaseName === $overview['activeDatabase'],
                ];
            }
            foreach ($overview['tables'] as $table) {
                $tableName = (string) ($table['table_name'] ?? '');
                $tableRows[] = [
                    ...$table,
                    'url' => $this->router->route('zara.database_admin.index', [
                        'database' => $overview['selectedDatabase'],
                        'table' => $tableName,
                    ]),
                    'selected' => $tableName === $selectedTable,
                    'rowClass' => $tableName === $selectedTable ? 'row-selected' : '',
                    'baseTable' => ($table['table_type'] ?? '') === 'BASE TABLE',
                    'engine' => $table['engine'] ?? '—',
                    'row_estimate' => $table['row_estimate'] ?? '—',
                    'size_bytes' => (int) ($table['size_bytes'] ?? 0),
                ];
            }
            foreach ($columns as &$column) {
                $column['nullableLabel'] = ($column['is_nullable'] ?? '') === 'YES' ? 'Yes' : 'No';
                $column['defaultLabel'] = $column['column_default'] ?? '—';
                $column['column_key'] = $column['column_key'] ?? '—';
                $column['extra'] = $column['extra'] ?? '—';
            }
            unset($column);
        }

        $viewData = [
            'overview' => $overview,
            'columns' => $columns,
            'columnCount' => count($columns),
            'tableRows' => $tableRows,
            'databaseLinks' => $databaseLinks,
            'selectedTable' => $selectedTable,
            'selectedDatabaseLabel' => is_array($overview)
                ? (($overview['selectedDatabase'] ?? '') === ($overview['activeDatabase'] ?? '') ? 'Application database' : 'Managed database')
                : '',
            'isActiveDatabase' => is_array($overview)
                && ($overview['selectedDatabase'] ?? '') === ($overview['activeDatabase'] ?? ''),
            'pageError' => $pageError,
            'flashSuccess' => $this->flashString('zara_db_admin_success'),
            'flashError' => $this->flashString('zara_db_admin_error'),
            'csrfField' => $this->csrf->getFieldName(),
            'csrfToken' => $this->csrf->getToken(),
            'urls' => [
                'index' => $this->router->route('zara.database_admin.index'),
                'createDatabase' => $this->router->route('zara.database_admin.database.create'),
                'dropDatabase' => $this->router->route('zara.database_admin.database.drop'),
                'createTable' => $this->router->route('zara.database_admin.table.create'),
                'dropTable' => $this->router->route('zara.database_admin.table.drop'),
                'createColumn' => $this->router->route('zara.database_admin.column.create'),
                'dropColumn' => $this->router->route('zara.database_admin.column.drop'),
                'css' => $this->router->route('zara.database_admin.asset.css'),
                'js' => $this->router->route('zara.database_admin.asset.js'),
            ],
        ];

        return $this->renderPage($viewData);
    }

    #[Post('/databases', name: 'database.create')]
    public function createDatabase(RequestInterface $request): ResponseInterface
    {
        if (($denied = $this->adminGuard()) !== null) return $denied;
        if (($csrfFailure = $this->csrfFailure($request)) !== null) return $csrfFailure;
        $post = $request->getPostParams();
        $name = trim($post->getString('name'));
        return $this->runAction(
            fn () => $this->databaseAdmin->createDatabase($name),
            'Database "' . $name . '" created.',
            $name !== '' ? $name : $this->databaseAdmin->activeDatabase(),
        );
    }

    #[Post('/databases/drop', name: 'database.drop')]
    public function dropDatabase(RequestInterface $request): ResponseInterface
    {
        if (($denied = $this->adminGuard()) !== null) return $denied;
        if (($csrfFailure = $this->csrfFailure($request)) !== null) return $csrfFailure;
        $post = $request->getPostParams();
        $name = trim($post->getString('name'));
        $confirmation = trim($post->getString('confirmation'));
        return $this->runAction(
            fn () => $this->databaseAdmin->dropDatabase($name, $confirmation),
            'Database "' . $name . '" deleted.',
            $this->databaseAdmin->activeDatabase(),
        );
    }

    #[Post('/tables', name: 'table.create')]
    public function createTable(RequestInterface $request): ResponseInterface
    {
        if (($denied = $this->adminGuard()) !== null) return $denied;
        if (($csrfFailure = $this->csrfFailure($request)) !== null) return $csrfFailure;
        $post = $request->getPostParams();
        $database = trim($post->getString('database'));
        $table = trim($post->getString('table'));
        return $this->runAction(
            fn () => $this->databaseAdmin->createTable($database, $table),
            'Table "' . $table . '" created.',
            $database,
        );
    }

    #[Post('/tables/drop', name: 'table.drop')]
    public function dropTable(RequestInterface $request): ResponseInterface
    {
        if (($denied = $this->adminGuard()) !== null) return $denied;
        if (($csrfFailure = $this->csrfFailure($request)) !== null) return $csrfFailure;
        $post = $request->getPostParams();
        $database = trim($post->getString('database'));
        $table = trim($post->getString('table'));
        $confirmation = trim($post->getString('confirmation'));
        return $this->runAction(
            fn () => $this->databaseAdmin->dropTable($database, $table, $confirmation),
            'Table "' . $table . '" deleted.',
            $database,
        );
    }

    #[Post('/columns', name: 'column.create')]
    public function addColumn(RequestInterface $request): ResponseInterface
    {
        if (($denied = $this->adminGuard()) !== null) return $denied;
        if (($csrfFailure = $this->csrfFailure($request)) !== null) return $csrfFailure;
        $post = $request->getPostParams();
        $database = trim($post->getString('database'));
        $table = trim($post->getString('table'));
        $column = trim($post->getString('column'));
        return $this->runAction(
            fn () => $this->databaseAdmin->addColumn(
                $database,
                $table,
                $column,
                $post->getString('type'),
                $post->getInt('length', 150),
            ),
            'Column "' . $column . '" added.',
            $database,
            $table,
        );
    }

    #[Post('/columns/drop', name: 'column.drop')]
    public function dropColumn(RequestInterface $request): ResponseInterface
    {
        if (($denied = $this->adminGuard()) !== null) return $denied;
        if (($csrfFailure = $this->csrfFailure($request)) !== null) return $csrfFailure;
        $post = $request->getPostParams();
        $database = trim($post->getString('database'));
        $table = trim($post->getString('table'));
        $column = trim($post->getString('column'));
        $confirmation = trim($post->getString('confirmation'));
        return $this->runAction(
            fn () => $this->databaseAdmin->dropColumn($database, $table, $column, $confirmation),
            'Column "' . $column . '" deleted.',
            $database,
            $table,
        );
    }

    #[Get('/assets/admin.css', name: 'asset.css')]
    public function stylesheet(): ResponseInterface
    {
        return $this->packageAsset('admin.css', 'text/css; charset=utf-8');
    }

    #[Get('/assets/admin.js', name: 'asset.js')]
    public function script(): ResponseInterface
    {
        return $this->packageAsset('admin.js', 'application/javascript; charset=utf-8');
    }

    private function adminGuard(): ?ResponseInterface
    {
        $identity = $this->authentication->user();
        if ($identity === null) {
            try {
                return new RedirectResponse($this->router->route('login'));
            } catch (Throwable) {
                return new RedirectResponse('/login');
            }
        }
        $configuredIds = $_ENV[AdminModule::ADMIN_USER_IDS_ENV]
            ?? $_SERVER[AdminModule::ADMIN_USER_IDS_ENV]
            ?? getenv(AdminModule::ADMIN_USER_IDS_ENV);
        $adminIds = is_string($configuredIds)
            ? array_values(array_filter(array_map('trim', explode(',', $configuredIds)), static fn (string $id): bool => $id !== ''))
            : [];
        $hasAdminRole = $this->authorization->hasAnyRole($identity, [
            AdminModule::ROLE_ADMIN,
            AdminModule::ROLE_ADMIN_ALIAS,
        ]);
        $hasPermission = $this->authorization->isGranted($identity, AdminModule::PERMISSION_ACCESS);
        $isExplicitlyAllowed = in_array((string) $identity->getId(), $adminIds, true);
        if (!$hasAdminRole && !$hasPermission && !$isExplicitlyAllowed) {
            return new Response('Administrator access required.', 403, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return null;
    }

    private function csrfFailure(RequestInterface $request): ?ResponseInterface
    {
        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if ($this->csrf->isValid($token)) {
            return null;
        }

        return new Response('Invalid CSRF token.', 403, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    private function runAction(callable $action, string $success, string $database, ?string $table = null): ResponseInterface
    {
        try {
            $action();
            $this->session->setFlash('zara_db_admin_success', $success);
        } catch (\InvalidArgumentException $exception) {
            $this->session->setFlash('zara_db_admin_error', $exception->getMessage());
        } catch (Throwable) {
            $this->session->setFlash('zara_db_admin_error', 'The operation was rejected or failed. Check the SQL privileges.');
        }

        $params = [];
        if ($database !== '') $params['database'] = $database;
        if ($table !== null && $table !== '') $params['table'] = $table;
        return new RedirectResponse($this->router->route('zara.database_admin.index', $params));
    }

    private function flashString(string $key): ?string
    {
        $value = $this->session->getFlash($key);
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** @param array<string, mixed> $data */
    private function renderPage(array $data): ResponseInterface
    {
        return $this->view->render('@zara-database-admin/dashboard', $data)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'same-origin')
            ->withHeader('Content-Security-Policy', "default-src 'self'; style-src 'self'; script-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    }

    private function packageAsset(string $filename, string $contentType): ResponseInterface
    {
        $path = dirname(__DIR__) . '/Resources/' . $filename;
        $content = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($content)) {
            return new Response('Resource not found.', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        return new Response($content, 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
