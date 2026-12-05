<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use InvalidArgumentException;
use Throwable;
use Zara\Core\Config\Env;
use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\Exceptions\ConnectionException;
use Zara\Database\Exceptions\QueryException;
use Zara\Studio\Database\MysqlStudioDatabaseProvisioner;
use Zara\Studio\Database\SqliteStudioDatabaseProvisioner;
use Zara\Studio\Database\StudioDatabaseProvisionerInterface;
use Zara\Studio\Database\PostgresStudioDatabaseProvisioner;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\View\Interfaces\ViewInterface;

/** HTTP endpoints for Studio's separate server-level database administration. */
final class StudioDatabaseProvisioningController
{
    private const FLASH_SUCCESS = 'studio.database_admin.success';
    private const FLASH_ERROR = 'studio.database_admin.error';

    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioDatabaseProvisionerInterface $provisioner,
        private readonly PostgresStudioDatabaseProvisioner $postgresProvisioner,
        private readonly SqliteStudioDatabaseProvisioner $sqliteProvisioner,
        private readonly StudioConnectionManager $connections,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
    ) {
    }

    public function index(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertAnyPermission(['database.view', 'database.create', 'database.delete']);

        $profile = $this->connections->profile();
        $source = $request->getQueryParams()->getString('source');
        if ($profile !== null
            && ($profile['driver'] ?? 'mysql') !== 'mysql'
            && !in_array($source, ['mysql', 'postgres', 'sqlite'], true)) {
            return $this->connectedDatabaseIndex($profile);
        }

        $engineKey = $source === 'postgres' ? 'postgres' : ($source === 'sqlite' ? 'sqlite' : 'mysql');
        $provisioner = $this->provisionerFor($engineKey);
        $engine = match ($engineKey) {
            'postgres' => 'PostgreSQL',
            'sqlite' => 'SQLite',
            default => 'MySQL',
        };
        $configurationError = $provisioner->configurationError() ?? '';
        $pageError = '';
        $inventory = [
            'databases' => [],
            'databaseCount' => 0,
            'tableCount' => null,
            'totalSizeBytes' => 0,
            'storageLabel' => '0 B',
        ];
        $overview = null;
        $selectedDatabase = '';
        $search = trim($request->getQueryParams()->getString('q'));

        if ($configurationError === '') {
            try {
                $inventory = $provisioner->inventory();
                $availableNames = array_map(
                    static fn (array $database): string => (string) ($database['database_name'] ?? ''),
                    $inventory['databases'],
                );
                $requestedDatabase = $request->getQueryParams()->getString('database');

                if ($requestedDatabase !== '') {
                    if (in_array($requestedDatabase, $availableNames, true)) {
                        $selectedDatabase = $requestedDatabase;
                    } else {
                        $pageError = 'The selected database is not visible to this server account.';
                    }
                } else {
                    $activeDatabase = $profile['database'] ?? '';
                    if ($activeDatabase !== '' && in_array($activeDatabase, $availableNames, true)) {
                        $selectedDatabase = $activeDatabase;
                    }
                    foreach ($inventory['databases'] as $database) {
                        if ($selectedDatabase !== '') {
                            break;
                        }
                        $candidate = (string) ($database['database_name'] ?? '');
                        if ($this->isManageableDatabase($candidate)) {
                            $selectedDatabase = $candidate;
                            break;
                        }
                    }
                }

                if ($selectedDatabase !== '' && !$this->isManageableDatabase($selectedDatabase)) {
                    $pageError = 'This database name is visible but cannot be managed through Studio.';
                    $selectedDatabase = '';
                }

                if ($selectedDatabase !== '') {
                    try {
                        $overview = $provisioner->databaseOverview($selectedDatabase);
                    } catch (InvalidArgumentException) {
                        $pageError = 'The selected database is not available for inspection.';
                        $selectedDatabase = '';
                    }
                }
            } catch (ConnectionException $exception) {
                $pageError = sprintf('Studio could not connect to the %s server. Check the dedicated server credentials, host, port, and TLS configuration.', $engine);
            } catch (QueryException $exception) {
                $pageError = sprintf('Studio connected to %s but could not read database metadata. Check the dedicated account privileges and server logs.', $engine);
            } catch (Throwable) {
                $pageError = sprintf('Studio could not load the %s database inventory. Check the dedicated server connection configuration.', $engine);
            }
        }

        $databaseRows = [];
        foreach ($inventory['databases'] as $database) {
            $name = (string) ($database['database_name'] ?? '');
            if ($search !== '' && stripos($name, $search) === false) {
                continue;
            }
            $manageable = $engineKey === 'sqlite'
                ? ($provisioner instanceof SqliteStudioDatabaseProvisioner && $provisioner->isValidDatabaseName($name))
                : $this->isManageableDatabase($name, $engineKey === 'postgres' ? 63 : 64);
            $params = ['database' => $name, 'source' => $engineKey];
            if ($search !== '') {
                $params['q'] = $search;
            }
            $databaseRows[] = [
                'name' => $name,
                'engine' => $engine,
                'source' => $engineKey,
                'url' => $manageable ? $this->router->route('studio.database_admin.index', $params) : '',
                'selected' => $name === $selectedDatabase,
                'tableCount' => $database['table_count'] ?? '—',
                'storageLabel' => (string) ($database['size_label'] ?? $this->formatBytes((int) ($database['size_bytes'] ?? 0))),
                'manageable' => $manageable,
            ];
        }

        $tableRows = [];
        if (is_array($overview)) {
            foreach ($overview['tables'] ?? [] as $table) {
                $tableRows[] = [
                    'name' => (string) ($table['table_name'] ?? ''),
                    'type' => (string) ($table['table_type'] ?? 'TABLE'),
                    'engine' => (string) ($table['engine'] ?? '—'),
                    'rowEstimate' => $table['row_estimate'] ?? '—',
                    'storageLabel' => $this->formatBytes((int) ($table['size_bytes'] ?? 0)),
                ];
            }
        }
        $selectedSchema = is_array($overview['schema'] ?? null) ? $overview['schema'] : [];

        return $this->render('studio/database-index', [
            'pageTitle' => 'Databases · Studio',
            'configurationError' => $configurationError,
            'pageError' => $pageError,
            'flashSuccess' => $this->session->getFlash(self::FLASH_SUCCESS, ''),
            'flashError' => $this->session->getFlash(self::FLASH_ERROR, ''),
            'databaseRows' => $databaseRows,
            'databaseCount' => (int) $inventory['databaseCount'],
            'tableCount' => $inventory['tableCount'] ?? '—',
            'storageLabel' => (string) $inventory['storageLabel'],
            'selectedDatabase' => $selectedDatabase,
            'databaseCreateFormUrl' => $this->router->route('studio.database_admin.create_form', ['source' => $engineKey]),
            'activeConnection' => $profile === null ? [] : [
                'driver' => match ($profile['driver'] ?? 'mysql') {
                    'postgres' => 'PostgreSQL',
                    'sqlite' => 'SQLite',
                    default => 'MySQL',
                },
                'database' => $profile['database'] ?? '',
            ],
            'connectedDatabaseUrl' => $profile !== null && ($profile['driver'] ?? 'mysql') !== 'mysql'
                ? $this->router->route('studio.database_admin.index', ['source' => 'active'])
                : '',
            'mysqlInventoryUrl' => $this->router->route('studio.database_admin.index', ['source' => 'mysql']),
            'postgresInventoryUrl' => $this->router->route('studio.database_admin.index', ['source' => 'postgres']),
            'isConnectedDatabase' => false,
            'selectedEngine' => $engine,
            'selectedCharsetLabel' => $engineKey === 'mysql' ? 'Charset' : 'Encoding',
            'selectedIsProtectedDatabase' => $selectedDatabase !== ''
                && (
                    strcasecmp($selectedDatabase, Env::raw('DB_NAME') ?? '') === 0
                    || ($profile !== null
                        && ($profile['driver'] ?? '') === $engineKey
                        && strcasecmp($selectedDatabase, $profile['database'] ?? '') === 0)
                ),
            'selectedCharset' => (string) ($selectedSchema['charset_name'] ?? ''),
            'selectedCollation' => (string) ($selectedSchema['collation_name'] ?? ''),
            'selectedTableCount' => count($tableRows),
            'selectedStorageLabel' => is_array($overview) ? (string) $overview['storageLabel'] : '0 B',
            'tableRows' => $tableRows,
            'searchQuery' => $search,
            'databaseSource' => $engineKey,
        ]);
    }

    /**
     * The server-level inventory is MySQL-only. For a live PostgreSQL or
     * SQLite Studio profile, show metadata from that actual connection instead
     * of presenting the unrelated MySQL admin inventory as the active database.
     *
     * @param array<string, string> $profile
     */
    private function connectedDatabaseIndex(array $profile): ResponseInterface
    {
        $driver = $profile['driver'] ?? '';
        $engine = match ($driver) {
            'postgres' => 'PostgreSQL',
            'sqlite' => 'SQLite',
            default => throw new InvalidArgumentException('Unsupported Studio database driver.'),
        };
        $databaseName = $profile['database'] ?? '';
        $charsetLabel = 'Encoding';
        $charset = '';
        $collation = '';
        $pageError = '';
        $tableRows = [];

        try {
            $database = $this->connections->database();
            $inspector = $this->connections->inspector();
            $driver = $inspector->dialectKey();
            $engine = match ($driver) {
                'postgres' => 'PostgreSQL',
                'sqlite' => 'SQLite',
                default => throw new InvalidArgumentException('Unsupported Studio database driver.'),
            };
            if ($driver === 'postgres') {
                $metadata = $database->fetchOne(
                    'SELECT pg_encoding_to_char(encoding) AS charset_name, datcollate AS collation_name
                     FROM pg_database WHERE datname = current_database()'
                ) ?? [];
                $charset = (string) ($metadata['charset_name'] ?? '');
                $collation = (string) ($metadata['collation_name'] ?? '');
            } else {
                $metadata = $database->fetchOne('PRAGMA encoding') ?? [];
                $charset = (string) ($metadata['encoding'] ?? '');
            }

            foreach ($inspector->listTables() as $name) {
                $table = $inspector->inspectTable($name);
                $tableRows[] = [
                    'name' => $table->name,
                    'type' => 'TABLE',
                    'engine' => '',
                    'columnCount' => count($table->columns),
                    'rowEstimate' => '—',
                    'storageLabel' => '',
                ];
            }
        } catch (InvalidArgumentException) {
            $pageError = 'Studio could not identify the active database engine.';
        } catch (ConnectionException | QueryException) {
            $pageError = sprintf('Studio could not read metadata from the active %s connection.', $engine);
        }

        $databaseRows = $databaseName === '' ? [] : [[
            'name' => $databaseName,
            'engine' => $engine,
            'url' => $this->router->route('studio.database_admin.index'),
            'selected' => true,
            'tableCount' => count($tableRows),
            'storageLabel' => '—',
            'manageable' => true,
        ]];

        return $this->render('studio/database-index', [
            'pageTitle' => 'Databases · Studio',
            'configurationError' => '',
            'pageError' => $pageError,
            'flashSuccess' => $this->session->getFlash(self::FLASH_SUCCESS, ''),
            'flashError' => $this->session->getFlash(self::FLASH_ERROR, ''),
            'databaseRows' => $databaseRows,
            'databaseCount' => count($databaseRows),
            'tableCount' => count($tableRows),
            'storageLabel' => '—',
            'selectedDatabase' => $databaseName,
            'isConnectedDatabase' => true,
            'selectedEngine' => $engine,
            'selectedCharsetLabel' => $charsetLabel,
            'selectedIsProtectedDatabase' => false,
            'selectedCharset' => $charset,
            'selectedCollation' => $collation,
            'selectedTableCount' => count($tableRows),
            'selectedStorageLabel' => '—',
            'tableRows' => $tableRows,
            'searchQuery' => '',
            'activeConnection' => [
                'driver' => $engine,
                'database' => $databaseName,
            ],
            'mysqlInventoryUrl' => $this->router->route('studio.database_admin.index', ['source' => 'mysql']),
            'postgresInventoryUrl' => $this->router->route('studio.database_admin.index', ['source' => 'postgres']),
            'databaseCreateFormUrl' => $this->router->route('studio.database_admin.create_form', ['source' => $driver]),
            'createTableUrl' => $this->router->route('studio.schema.create_form'),
            'databaseSource' => $driver,
            'connectedDatabaseUrl' => '',
        ]);
    }

    public function createForm(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.create');
        $profile = $this->connections->profile();
        $source = $request->getQueryParams()->getString('source');
        $engineKey = in_array($source, ['mysql', 'postgres', 'sqlite'], true)
            ? $source
            : match ($profile['driver'] ?? 'mysql') {
                'postgres' => 'postgres',
                'sqlite' => 'sqlite',
                default => 'mysql',
            };
        $engine = match ($engineKey) {
            'postgres' => 'PostgreSQL',
            'sqlite' => 'SQLite',
            default => 'MySQL',
        };
        $hostKey = $engineKey === 'postgres' ? 'STUDIO_PG_ADMIN_HOST' : ($engineKey === 'sqlite' ? '' : 'STUDIO_MYSQL_ADMIN_HOST');
        $portKey = $engineKey === 'postgres' ? 'STUDIO_PG_ADMIN_PORT' : ($engineKey === 'sqlite' ? '' : 'STUDIO_MYSQL_ADMIN_PORT');
        $userKey = $engineKey === 'postgres' ? 'STUDIO_PG_ADMIN_USER' : ($engineKey === 'sqlite' ? '' : 'STUDIO_MYSQL_ADMIN_USER');
        $passKey = $engineKey === 'postgres' ? 'STUDIO_PG_ADMIN_PASS' : ($engineKey === 'sqlite' ? '' : 'STUDIO_MYSQL_ADMIN_PASS');
        $provisioner = $this->provisionerFor($engineKey);
        $configurationError = $provisioner->configurationError() ?? '';
        $collations = $engineKey === 'mysql'
            && $configurationError === ''
            && $provisioner instanceof MysqlStudioDatabaseProvisioner
                ? $provisioner->collations()
                : [];

        return $this->render('studio/database-setup', [
            'pageTitle' => 'Create database · Studio',
            'configurationError' => $configurationError,
            'targetDatabase' => '',
            'selectedEngine' => $engine,
            'databaseSource' => $engineKey,
            'collations' => $collations,
            'selectedCollation' => 'utf8mb4_unicode_ci',
            'adminHostVariable' => $hostKey,
            'adminPortVariable' => $portKey,
            'adminUserVariable' => $userKey,
            'adminPasswordVariable' => $passKey,
            'defaultAdminPort' => match ($engineKey) {
                'postgres' => '5432',
                'sqlite' => '',
                default => '3306',
            },
            'flashSuccess' => $this->session->getFlash(self::FLASH_SUCCESS, ''),
            'flashError' => $this->session->getFlash(self::FLASH_ERROR, ''),
        ]);
    }

    public function createDatabase(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.create');
        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }

        $name = trim($request->getPostParams()->getString('name'));
        $profile = $this->connections->profile();
        $source = $request->getPostParams()->getString('source');
        $engineKey = in_array($source, ['mysql', 'postgres', 'sqlite'], true)
            ? $source
            : match ($profile['driver'] ?? 'mysql') {
                'postgres' => 'postgres',
                'sqlite' => 'sqlite',
                default => 'mysql',
            };
        $engine = match ($engineKey) {
            'postgres' => 'PostgreSQL',
            'sqlite' => 'SQLite',
            default => 'MySQL',
        };
        $collation = trim($request->getPostParams()->getString('collation'));
        try {
            $this->provisionerFor($engineKey)->createDatabase($name, $collation === '' ? null : $collation);
        } catch (InvalidArgumentException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
            return new RedirectResponse($this->router->route('studio.database_admin.create_form', ['source' => $engineKey]));
        } catch (ConnectionException | QueryException) {
            $this->session->setFlash(
                self::FLASH_ERROR,
                $engineKey === 'sqlite'
                    ? 'Studio could not create the SQLite database file. Check that the project storage directory is writable.'
                    : sprintf('Studio could not create the database. Check the dedicated %s server credentials and confirm that this account has the required CREATE/CREATEDB privilege.', $engine)
            );
            return new RedirectResponse($this->router->route('studio.database_admin.create_form', ['source' => $engineKey]));
        } catch (Throwable) {
            $this->session->setFlash(
                self::FLASH_ERROR,
                $engineKey === 'sqlite'
                    ? 'Studio could not create the SQLite database file. Check that the project storage directory is writable.'
                    : sprintf('Studio could not create the database. Check the dedicated %s server connection configuration.', $engine)
            );
            return new RedirectResponse($this->router->route('studio.database_admin.create_form', ['source' => $engineKey]));
        }

        $message = sprintf(
            $engineKey === 'sqlite'
                ? 'SQLite database "%s" was created as a file in the project storage directory. Connect to it from Studio to browse and manage its schema.'
                : 'Database "%s" was created using the separate Studio server connection. Connect to it from Studio to browse and manage its schema.',
            $name,
        );
        $this->session->setFlash(self::FLASH_SUCCESS, $message);

        $profile = $this->connections->profile();
        $params = ['database' => $name, 'source' => $engineKey];

        return new RedirectResponse($this->router->route('studio.database_admin.index', $params));
    }

    public function dropDatabase(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.delete');
        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }

        $post = $request->getPostParams();
        $name = trim($post->getString('name'));
        $confirmation = trim($post->getString('confirmation'));
        $profile = $this->connections->profile();
        $source = $post->getString('source');
        $engineKey = in_array($source, ['mysql', 'postgres', 'sqlite'], true)
            ? $source
            : match ($profile['driver'] ?? 'mysql') {
                'postgres' => 'postgres',
                'sqlite' => 'sqlite',
                default => 'mysql',
            };
        $engine = match ($engineKey) {
            'postgres' => 'PostgreSQL',
            'sqlite' => 'SQLite',
            default => 'MySQL',
        };
        $params = ['source' => $engineKey];
        if ($name !== '') {
            $params['database'] = $name;
        }

        try {
            if ($profile !== null && ($profile['driver'] ?? '') === $engineKey
                && strcasecmp($profile['database'] ?? '', $name) === 0) {
                throw new InvalidArgumentException('The database currently connected in Studio cannot be deleted.');
            }
            $this->provisionerFor($engineKey)->dropDatabase($name, $confirmation);
        } catch (InvalidArgumentException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
            return new RedirectResponse($this->router->route('studio.database_admin.index', $params));
        } catch (ConnectionException | QueryException) {
            $this->session->setFlash(
                self::FLASH_ERROR,
                $engineKey === 'sqlite'
                    ? 'Studio could not delete the SQLite database file. Check the project storage permissions.'
                    : sprintf('Studio could not delete the database. Check the dedicated %s server credentials and confirm that this account has the DROP privilege.', $engine)
            );
            return new RedirectResponse($this->router->route('studio.database_admin.index', $params));
        }

        if ($profile !== null
            && ($profile['driver'] ?? 'mysql') === $engineKey
            && strcasecmp($profile['database'] ?? '', $name) === 0) {
            $this->connections->disconnect();
        }

        $message = sprintf('Database "%s" was deleted.', $name);
        $this->session->setFlash(self::FLASH_SUCCESS, $message);

        return new RedirectResponse($this->router->route('studio.database_admin.index', ['source' => $engineKey]));
    }

    /** @param array<string, mixed> $data */
    private function render(string $template, array $data): ResponseInterface
    {
        return $this->view->render($template, $data + [
            'activePage' => 'databases',
            'signedIn' => true,
            'indexUrl' => $this->router->route('studio.index'),
            'connectionsUrl' => $this->router->route('studio.connections'),
            'activeConnection' => [],
            'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            'databaseCreateFormUrl' => $this->router->route('studio.database_admin.create_form'),
            'databaseCreateUrl' => $this->router->route('studio.database_admin.create'),
            'databaseDropUrl' => $this->router->route('studio.database_admin.drop'),
            'mysqlInventoryUrl' => '',
            'connectedDatabaseUrl' => '',
            'commandsUrl' => $this->router->route('studio.commands'),
            'queriesUrl' => $this->router->route('studio.queries'),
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

    private function provisionerFor(string $engine): StudioDatabaseProvisionerInterface
    {
        return match ($engine) {
            'mysql' => $this->provisioner,
            'postgres' => $this->postgresProvisioner,
            'sqlite' => $this->sqliteProvisioner,
            default => throw new InvalidArgumentException('Choose MySQL, PostgreSQL, or SQLite database administration.'),
        };
    }

    private function isManageableDatabase(string $name, int $maxLength = 64): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,' . ($maxLength - 1) . '}$/D', $name) === 1;
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) max(0, $bytes);
        $unit = 0;
        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return number_format($size, $unit === 0 ? 0 : 1) . ' ' . $units[$unit];
    }
}
