<?php

declare(strict_types=1);

namespace Zara\Studio;

use Zara\Cache\Driver\FilesystemCache;
use Zara\Container\Container;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\ResponseFactoryInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\DatabaseInterface;
use Psr\Log\LoggerInterface;
use Zara\Studio\Browsing\DataBrowser;
use Zara\Studio\Browsing\DataBrowserInterface;
use Zara\Studio\Browsing\StudioSqlBuilder;
use Zara\Studio\Browsing\StudioFieldSpecFactory;
use Zara\Studio\Browsing\ValueRenderer;
use Zara\Studio\Console\StudioCommandRunner;
use Zara\Studio\Database\Console\DatabaseConsoleManager;
use Zara\Studio\Database\Console\DestructiveQueryDetector;
use Zara\Studio\Database\MysqlStudioDatabaseProvisioner;
use Zara\Studio\Database\PostgresStudioDatabaseProvisioner;
use Zara\Studio\Database\SqliteStudioDatabaseProvisioner;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\Studio\Database\StudioDatabaseProvisionerInterface;
use Zara\Studio\Editing\RowEditor;
use Zara\Studio\Editing\RowEditorInterface;
use Zara\Studio\Http\StudioController;
use Zara\Studio\Http\StudioAuthController;
use Zara\Studio\Http\StudioCommandController;
use Zara\Studio\Http\StudioConnectionController;
use Zara\Studio\Http\StudioSchemaController;
use Zara\Studio\Http\StudioCredential;
use Zara\Studio\Http\StudioDatabaseProvisioningController;
use Zara\Studio\Http\StudioGate;
use Zara\Studio\Http\StudioImportController;
use Zara\Studio\Http\StudioQueryController;
use Zara\Studio\Http\StudioUserController;
use Zara\Studio\Http\StudioAdminController;
use Zara\Studio\Http\StudioAssetController;
use Zara\Studio\Http\SchemaDiagramController;
use Zara\Studio\Http\StudioResources;
use Zara\Studio\Navigation\StudioMenuRegistry;
use Zara\Studio\Quoting\SqlQuoterInterface;
use Zara\Studio\Quoting\StudioQuoterFactory;
use Zara\Studio\Schema\CachingSchemaInspector;
use Zara\Studio\Schema\SchemaInspectorFactory;
use Zara\Studio\Schema\SchemaInspectorInterface;
use Zara\View\Engine\TemplateEngine;
use Zara\View\View;

/**
 * Studio's installation, entirely inside the framework.
 *
 * Studio is a development tool, not a feature of the application that happens
 * to use Zara: its service graph and its route table are identical for every
 * project, so an application has nothing to configure and nothing to copy. The
 * mount point is `/studio` for the same reason — it sits beside the app's own
 * routes rather than inside them.
 *
 * Called by the bootstrap in a development environment only. Outside dev the
 * services are never defined and the routes are never registered, so a
 * production deployment has no Studio surface to misconfigure; StudioGate
 * remains the second line of defence for whatever routing does say.
 *
 * Studio stores its own login in the host project's storage/credentials.php —
 * not in an account, role or permission of the app. Existing environment
 * credentials remain supported. Its compiled templates and schema snapshots
 * live under storage/cache/zara/studio.
 */
final class StudioModule
{
    public const ROUTE_PREFIX = 'studio';

    public static function register(Container $container, bool $debug): void
    {
        self::registerServices($container, $debug);
        self::registerRoutes($container->get(RouterInterface::class));
    }

    /**
     * Mirrors what an application used to declare by hand, ~100 lines of
     * framework internals it had no reason to read.
     */
    private static function registerServices(Container $container, bool $debug): void
    {
        $projectRoot = (string) $container->getParameter('root');

        $container->define(SqlQuoterInterface::class, [
            'callable' => StudioQuoterFactory::class . '::forDatabase',
            'scope' => 'singleton',
            'public' => true,
            'arguments' => ['@' . DatabaseInterface::class],
        ]);

        // The inspector is cached on purpose: RowEditor::refreshCache() only
        // fires when it receives a CachingSchemaInspector instance.
        $container->define('Zara\Studio\Schema\RawSchemaInspector', [
            'callable' => SchemaInspectorFactory::class . '::forDatabase',
            'scope' => 'singleton',
            'public' => false,
            'arguments' => ['@' . DatabaseInterface::class, '@' . SqlQuoterInterface::class],
        ]);

        // Studio's schema snapshots use project-local storage, independently of
        // both the framework package and the application's PSR-16 cache.
        $container->define('Zara\Studio\Schema\StudioSchemaCache', [
            'callable' => FilesystemCache::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                'directory' => StudioResources::schemaCachePath($projectRoot),
                'CacheSerializerInterface' => '@Zara\Cache\Serializer\CacheSerializerInterface',
            ],
        ]);

        $container->define(CachingSchemaInspector::class, [
            'callable' => CachingSchemaInspector::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'inner' => '@Zara\Studio\Schema\RawSchemaInspector',
                'cache' => '@Zara\Studio\Schema\StudioSchemaCache',
            ],
        ]);

        $container->alias(SchemaInspectorInterface::class, CachingSchemaInspector::class);

        // Server-level provisioning uses dedicated MySQL/PostgreSQL accounts.
        // It never reuses the application's DatabaseInterface connection or credentials.
        $container->define(MysqlStudioDatabaseProvisioner::class, [
            'callable' => MysqlStudioDatabaseProvisioner::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => ['logger' => '@' . LoggerInterface::class],
        ]);
        $container->alias(StudioDatabaseProvisionerInterface::class, MysqlStudioDatabaseProvisioner::class);
        $container->define(PostgresStudioDatabaseProvisioner::class, [
            'callable' => PostgresStudioDatabaseProvisioner::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => ['logger' => '@' . LoggerInterface::class],
        ]);
        $container->define(SqliteStudioDatabaseProvisioner::class, [
            'callable' => SqliteStudioDatabaseProvisioner::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                'logger' => '@' . LoggerInterface::class,
                'projectRoot' => $projectRoot,
            ],
        ]);

        $container->define(StudioConnectionManager::class, [
            'callable' => StudioConnectionManager::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                'session' => '@' . SessionInterface::class,
                'logger' => '@' . LoggerInterface::class,
                'projectRoot' => $projectRoot,
            ],
        ]);

        $container->define(DatabaseConsoleManager::class, [
            'callable' => DatabaseConsoleManager::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                'connectionManager' => '@' . StudioConnectionManager::class,
                'session' => '@' . SessionInterface::class,
            ],
        ]);

        $container->define(StudioSqlBuilder::class, [
            'callable' => StudioSqlBuilder::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => ['@' . SqlQuoterInterface::class],
        ]);

        $container->define(ValueRenderer::class, [
            'callable' => ValueRenderer::class,
            'scope' => 'singleton',
            'public' => true,
        ]);

        $container->define(StudioFieldSpecFactory::class, [
            'callable' => StudioFieldSpecFactory::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => ['renderer' => '@' . ValueRenderer::class],
        ]);

        $container->define(DataBrowserInterface::class, [
            'callable' => DataBrowser::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                '@' . DatabaseInterface::class,
                '@' . SchemaInspectorInterface::class,
                '@' . StudioSqlBuilder::class,
            ],
        ]);

        $container->define(RowEditorInterface::class, [
            'callable' => RowEditor::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                '@' . DatabaseInterface::class,
                '@' . SchemaInspectorInterface::class,
                '@' . StudioSqlBuilder::class,
            ],
        ]);

        $container->define(StudioCredential::class, [
            'callable' => StudioCredential::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => ['projectRoot' => $projectRoot],
        ]);

        $container->define(StudioGate::class, [
            'callable' => StudioGate::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'credential' => '@' . StudioCredential::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
            ],
        ]);

        // Studio's templates ship inside the framework, so they cannot be
        // resolved by the application's view root: it renders through a second
        // TemplateEngine instance. See StudioResources.
        $container->define('Zara\Studio\Http\StudioTemplateEngineConfig', [
            'callable' => StudioResources::class . '::engineConfig',
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                'router' => '@' . RouterInterface::class,
                'cachePath' => StudioResources::viewCachePath($projectRoot),
                'projectRoot' => '%root%',
                'debug' => $debug,
            ],
        ]);

        $container->define('Zara\Studio\Http\StudioTemplateEngine', [
            'callable' => TemplateEngine::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => ['config' => '@Zara\Studio\Http\StudioTemplateEngineConfig'],
        ]);

        $container->define(StudioMenuRegistry::class, [
            'callable' => StudioMenuRegistry::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => ['router' => '@' . RouterInterface::class],
        ]);

        $container->define('Zara\Studio\Http\StudioBaseView', [
            'callable' => View::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                '@Zara\Studio\Http\StudioTemplateEngine',
                '@' . ResponseFactoryInterface::class,
            ],
        ]);

        $container->define('Zara\Studio\Http\StudioView', [
            'callable' => 'Zara\\Studio\\Http\\StudioView',
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                'inner' => '@Zara\\Studio\\Http\\StudioBaseView',
                'menu' => '@' . StudioMenuRegistry::class,
                'gate' => '@' . StudioGate::class,
                'router' => '@' . RouterInterface::class,
            ],
        ]);

        $container->define(StudioAuthController::class, [
            'callable' => StudioAuthController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'credential' => '@' . StudioCredential::class,
                'connections' => '@' . StudioConnectionManager::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\Studio\Http\StudioView',
            ],
        ]);

        $container->define(StudioImportController::class, [
            'callable' => StudioImportController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'connections' => '@' . StudioConnectionManager::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\Studio\Http\StudioView',
            ],
        ]);

        $container->define(StudioController::class, [
            'callable' => StudioController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'connections' => '@' . StudioConnectionManager::class,
                'renderer' => '@' . ValueRenderer::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\Studio\Http\StudioView',
                'fieldSpecFactory' => '@' . StudioFieldSpecFactory::class,
                'imports' => '@' . StudioImportController::class,
            ],
        ]);

        $container->define(StudioConnectionController::class, [
            'callable' => StudioConnectionController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'connections' => '@' . StudioConnectionManager::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\\Studio\\Http\\StudioView',
            ],
        ]);

        $container->define(StudioSchemaController::class, [
            'callable' => StudioSchemaController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'connections' => '@' . StudioConnectionManager::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\\Studio\\Http\\StudioView',
            ],
        ]);

        $container->define(StudioDatabaseProvisioningController::class, [
            'callable' => StudioDatabaseProvisioningController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'provisioner' => '@' . StudioDatabaseProvisionerInterface::class,
                'postgresProvisioner' => '@' . PostgresStudioDatabaseProvisioner::class,
                'sqliteProvisioner' => '@' . SqliteStudioDatabaseProvisioner::class,
                'connections' => '@' . StudioConnectionManager::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\\Studio\\Http\\StudioView',
            ],
        ]);

        $container->define(StudioCommandRunner::class, [
            'callable' => StudioCommandRunner::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'projectRoot' => $projectRoot,
                'router' => '@' . RouterInterface::class,
            ],
        ]);

        $container->define(StudioCommandController::class, [
            'callable' => StudioCommandController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'runner' => '@' . StudioCommandRunner::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\\Studio\\Http\\StudioView',
            ],
        ]);

        $container->define(StudioQueryController::class, [
            'callable' => StudioQueryController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'connections' => '@' . StudioConnectionManager::class,
                'consoleManager' => '@' . DatabaseConsoleManager::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\\Studio\\Http\\StudioView',
                'destructiveQueries' => '@' . DestructiveQueryDetector::class,
            ],
        ]);

        $container->define(DestructiveQueryDetector::class, [
            'callable' => DestructiveQueryDetector::class,
            'scope' => 'singleton',
            'public' => true,
        ]);

        $container->define(SchemaDiagramController::class, [
            'callable' => SchemaDiagramController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'connections' => '@' . StudioConnectionManager::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\\Studio\\Http\\StudioView',
            ],
        ]);

        $container->define(StudioUserController::class, [
            'callable' => StudioUserController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'connections' => '@' . StudioConnectionManager::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\\Studio\\Http\\StudioView',
            ],
        ]);

        $container->define(StudioAdminController::class, [
            'callable' => StudioAdminController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'credentials' => '@' . StudioCredential::class,
                'connections' => '@' . StudioConnectionManager::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\\Studio\\Http\\StudioView',
            ],
        ]);
    }

    private static function registerRoutes(RouterInterface $router): void
    {
        $existingRoutes = [];
        $hasStudioRoutes = false;
        $studioControllers = [
            StudioController::class,
            StudioAuthController::class,
            StudioImportController::class,
            StudioDatabaseProvisioningController::class,
            StudioConnectionController::class,
            StudioSchemaController::class,
            StudioCommandController::class,
            StudioQueryController::class,
            StudioUserController::class,
            StudioAdminController::class,
            SchemaDiagramController::class,
        ];
        foreach ($router->getRoutes() as $route) {
            $handler = (string) $route['handler'];
            $existingRoutes[$route['method'] . ' ' . $route['path'] . ' ' . $handler] = true;
            foreach ($studioControllers as $controller) {
                if (str_starts_with($handler, $controller)) {
                    $hasStudioRoutes = true;
                    break;
                }
            }
        }

        if (!isset($existingRoutes['GET /studio/assets/confirm.js ' . StudioAssetController::class . '::confirmScript'])) {
            $router->group(['prefix' => self::ROUTE_PREFIX], static function () use ($router): void {
                $router->get('/assets/confirm.js', [StudioAssetController::class, 'confirmScript'])
                    ->name('studio.assets.confirm');
            });
        }
        if (!isset($existingRoutes['GET /studio/assets/sql-highlight.js ' . StudioAssetController::class . '::sqlHighlightScript'])) {
            $router->group(['prefix' => self::ROUTE_PREFIX], static function () use ($router): void {
                $router->get('/assets/sql-highlight.js', [StudioAssetController::class, 'sqlHighlightScript'])
                    ->name('studio.assets.sql-highlight');
            });
        }
        if (!isset($existingRoutes['GET /studio/assets/sql-analyzer.js ' . StudioAssetController::class . '::analyzerScript'])) {
            $router->group(['prefix' => self::ROUTE_PREFIX], static function () use ($router): void {
                $router->get('/assets/sql-analyzer.js', [StudioAssetController::class, 'analyzerScript'])
                    ->name('studio.assets.sql-analyzer');
            });
        }

        if (!$hasStudioRoutes) {
            $router->group(['prefix' => self::ROUTE_PREFIX], static function () use ($router): void {
                $router->get('/login', [StudioAuthController::class, 'loginForm'])
                    ->name('studio.login');
                $router->post('/login', [StudioAuthController::class, 'doLogin'])
                    ->name('studio.login.submit');
                $router->post('/signup', [StudioAuthController::class, 'doSignup'])
                    ->name('studio.signup.submit');
            });
        }

        $router->group([
            'prefix' => self::ROUTE_PREFIX,
            'middlewares' => [StudioGate::class],
        ], static function () use ($router, $existingRoutes, $hasStudioRoutes): void {
            self::registerConnectionRoutes($router, $existingRoutes);
            self::registerDatabaseRoutes($router, $existingRoutes);
            self::registerTableDataRoutes($router, $existingRoutes);
            self::registerUserAdminRoutes($router, $existingRoutes);
            self::registerSchemaRoutes($router, $existingRoutes);
            self::registerImportExportRoutes($router, $existingRoutes);
            self::registerConsoleRoutes($router, $existingRoutes);
            self::registerDiagramRoutes($router, $existingRoutes);

            if (!$hasStudioRoutes) {
                $router->post('/logout', [StudioAuthController::class, 'logout'])
                    ->name('studio.logout');
            }
        });
    }

    /** @param array<string, true> $existingRoutes */
    private static function registerConnectionRoutes(RouterInterface $router, array $existingRoutes): void
    {
        if (!isset($existingRoutes['GET /studio/connections ' . StudioConnectionController::class . '::form'])) {
            $router->get('/connections', [StudioConnectionController::class, 'form'])
                ->name('studio.connections');
        }
        if (!isset($existingRoutes['POST /studio/connections/connect ' . StudioConnectionController::class . '::connect'])) {
            $router->post('/connections/connect', [StudioConnectionController::class, 'connect'])
                ->name('studio.connection.connect');
        }
        if (!isset($existingRoutes['POST /studio/connections/disconnect ' . StudioConnectionController::class . '::disconnect'])) {
            $router->post('/connections/disconnect', [StudioConnectionController::class, 'disconnect'])
                ->name('studio.connection.disconnect');
        }
        if (!isset($existingRoutes['POST /studio/connections/test ' . StudioConnectionController::class . '::test'])) {
            $router->post('/connections/test', [StudioConnectionController::class, 'test'])
                ->name('studio.connection.test');
        }
    }

    /** @param array<string, true> $existingRoutes */
    private static function registerDatabaseRoutes(RouterInterface $router, array $existingRoutes): void
    {
        if (!isset($existingRoutes['GET /studio/databases ' . StudioDatabaseProvisioningController::class . '::index'])) {
            $router->get('/databases', [StudioDatabaseProvisioningController::class, 'index'])
                ->name('studio.database_admin.index');
        }
        if (!isset($existingRoutes['GET /studio/databases/create ' . StudioDatabaseProvisioningController::class . '::createForm'])) {
            $router->get('/databases/create', [StudioDatabaseProvisioningController::class, 'createForm'])
                ->name('studio.database_admin.create_form');
        }
        if (!isset($existingRoutes['POST /studio/databases ' . StudioDatabaseProvisioningController::class . '::createDatabase'])) {
            $router->post('/databases', [StudioDatabaseProvisioningController::class, 'createDatabase'])
                ->name('studio.database_admin.create');
        }
        if (!isset($existingRoutes['POST /studio/databases/drop ' . StudioDatabaseProvisioningController::class . '::dropDatabase'])) {
            $router->post('/databases/drop', [StudioDatabaseProvisioningController::class, 'dropDatabase'])
                ->name('studio.database_admin.drop');
        }
    }

    /** @param array<string, true> $existingRoutes */
    private static function registerTableDataRoutes(RouterInterface $router, array $existingRoutes): void
    {
        if (!isset($existingRoutes['GET /studio ' . StudioController::class . '::index'])) {
            $router->get('/', [StudioController::class, 'index'])->name('studio.index');
        }
        if (!isset($existingRoutes['GET /studio/tables ' . StudioController::class . '::tables'])) {
            $router->get('/tables', [StudioController::class, 'tables'])->name('studio.tables');
        }
        if (!isset($existingRoutes['GET /studio/data ' . StudioController::class . '::dataBrowser'])) {
            $router->get('/data', [StudioController::class, 'dataBrowser'])->name('studio.data');
        }

        $tableConstraint = ['table' => '[A-Za-z0-9_-]+'];
        if (!isset($existingRoutes['GET /studio/tables/{table} ' . StudioController::class . '::browse'])) {
            $router->get('/tables/{table}', [StudioController::class, 'browse'])
                ->name('studio.browse')->where($tableConstraint);
        }
        if (!isset($existingRoutes['GET /studio/tables/{table}/create ' . StudioController::class . '::createForm'])) {
            $router->get('/tables/{table}/create', [StudioController::class, 'createForm'])
                ->name('studio.create')->where($tableConstraint);
        }
        if (!isset($existingRoutes['POST /studio/tables/{table}/create ' . StudioController::class . '::store'])) {
            $router->post('/tables/{table}/create', [StudioController::class, 'store'])
                ->name('studio.store')->where($tableConstraint);
        }
        if (!isset($existingRoutes['POST /studio/tables/{table}/generate ' . StudioController::class . '::generateSamples'])) {
            $router->post('/tables/{table}/generate', [StudioController::class, 'generateSamples'])
                ->name('studio.generate_samples')->where($tableConstraint);
        }
        if (!isset($existingRoutes['GET /studio/tables/{table}/edit ' . StudioController::class . '::editForm'])) {
            $router->get('/tables/{table}/edit', [StudioController::class, 'editForm'])
                ->name('studio.edit')->where($tableConstraint);
        }
        if (!isset($existingRoutes['POST /studio/tables/{table}/edit ' . StudioController::class . '::update'])) {
            $router->post('/tables/{table}/edit', [StudioController::class, 'update'])
                ->name('studio.update')->where($tableConstraint);
        }
        if (!isset($existingRoutes['POST /studio/tables/{table}/delete ' . StudioController::class . '::delete'])) {
            $router->post('/tables/{table}/delete', [StudioController::class, 'delete'])
                ->name('studio.delete')->where($tableConstraint);
        }
        if (!isset($existingRoutes['GET /studio/tables/{table}/row ' . StudioController::class . '::showRow'])) {
            $router->get('/tables/{table}/row', [StudioController::class, 'showRow'])
                ->name('studio.show')->where($tableConstraint);
        }
        if (!isset($existingRoutes['POST /studio/tables/{table}/delete-many ' . StudioController::class . '::deleteMany'])) {
            $router->post('/tables/{table}/delete-many', [StudioController::class, 'deleteMany'])
                ->name('studio.delete_many')->where($tableConstraint);
        }
    }

    /** @param array<string, true> $existingRoutes */
    private static function registerUserAdminRoutes(RouterInterface $router, array $existingRoutes): void
    {
        if (!isset($existingRoutes['GET /studio/users ' . StudioUserController::class . '::index'])) {
            $router->get('/users', [StudioUserController::class, 'index'])->name('studio.users');
        }
        if (!isset($existingRoutes['GET /studio/admins ' . StudioAdminController::class . '::index'])) {
            $router->get('/admins', [StudioAdminController::class, 'index'])->name('studio.admins');
        }
        if (!isset($existingRoutes['POST /studio/admins/create ' . StudioAdminController::class . '::create'])) {
            $router->post('/admins/create', [StudioAdminController::class, 'create'])->name('studio.admins.create');
        }
        if (!isset($existingRoutes['POST /studio/admins/update ' . StudioAdminController::class . '::update'])) {
            $router->post('/admins/update', [StudioAdminController::class, 'update'])->name('studio.admins.update');
        }
        if (!isset($existingRoutes['POST /studio/admins/delete ' . StudioAdminController::class . '::delete'])) {
            $router->post('/admins/delete', [StudioAdminController::class, 'delete'])->name('studio.admins.delete');
        }
        if (!isset($existingRoutes['POST /studio/users/accounts ' . StudioUserController::class . '::createDatabaseUser'])) {
            $router->post('/users/accounts', [StudioUserController::class, 'createDatabaseUser'])->name('studio.users.create');
        }
        if (!isset($existingRoutes['POST /studio/users/accounts/drop ' . StudioUserController::class . '::dropDatabaseUser'])) {
            $router->post('/users/accounts/drop', [StudioUserController::class, 'dropDatabaseUser'])->name('studio.users.drop');
        }
        if (!isset($existingRoutes['POST /studio/users/accounts/password ' . StudioUserController::class . '::changeDatabasePassword'])) {
            $router->post('/users/accounts/password', [StudioUserController::class, 'changeDatabasePassword'])->name('studio.users.password');
        }
        if (!isset($existingRoutes['POST /studio/users/grants ' . StudioUserController::class . '::changeDatabaseGrants'])) {
            $router->post('/users/grants', [StudioUserController::class, 'changeDatabaseGrants'])->name('studio.users.grants');
        }
    }

    /** @param array<string, true> $existingRoutes */
    private static function registerSchemaRoutes(RouterInterface $router, array $existingRoutes): void
    {
        if (!isset($existingRoutes['GET /studio/schema/tables/create ' . StudioSchemaController::class . '::createTableForm'])) {
            $router->get('/schema/tables/create', [StudioSchemaController::class, 'createTableForm'])
                ->name('studio.schema.create_form');
        }
        if (!isset($existingRoutes['POST /studio/schema/tables/create ' . StudioSchemaController::class . '::createTable'])) {
            $router->post('/schema/tables/create', [StudioSchemaController::class, 'createTable'])
                ->name('studio.schema.create');
        }
        if (!isset($existingRoutes['POST /studio/tables/{table}/drop ' . StudioSchemaController::class . '::dropTable'])) {
            $router->post('/tables/{table}/drop', [StudioSchemaController::class, 'dropTable'])
                ->name('studio.schema.drop')->where(['table' => '[A-Za-z0-9_-]+']);
        }
        if (!isset($existingRoutes['GET /studio/tables/{table}/columns ' . StudioSchemaController::class . '::addColumnsForm'])) {
            $router->get('/tables/{table}/columns', [StudioSchemaController::class, 'addColumnsForm'])
                ->name('studio.schema.alter_form')->where(['table' => '[A-Za-z0-9_-]+']);
        }
        if (!isset($existingRoutes['POST /studio/tables/{table}/columns ' . StudioSchemaController::class . '::addColumns'])) {
            $router->post('/tables/{table}/columns', [StudioSchemaController::class, 'addColumns'])
                ->name('studio.schema.alter')->where(['table' => '[A-Za-z0-9_-]+']);
        }
        if (!isset($existingRoutes['GET /studio/tables/{table}/designer ' . StudioSchemaController::class . '::tableDesigner'])) {
            $router->get('/tables/{table}/designer', [StudioSchemaController::class, 'tableDesigner'])
                ->name('studio.schema.designer')->where(['table' => '[A-Za-z0-9_-]+']);
        }
        if (!isset($existingRoutes['POST /studio/tables/{table}/designer ' . StudioSchemaController::class . '::mutateDesigner'])) {
            $router->post('/tables/{table}/designer', [StudioSchemaController::class, 'mutateDesigner'])
                ->name('studio.schema.designer.mutate')->where(['table' => '[A-Za-z0-9_-]+']);
        }
    }

    /** @param array<string, true> $existingRoutes */
    private static function registerImportExportRoutes(RouterInterface $router, array $existingRoutes): void
    {
        $tableConstraint = ['table' => '[A-Za-z0-9_-]+'];
        if (!isset($existingRoutes['POST /studio/tables/{table}/import ' . StudioImportController::class . '::importData'])) {
            $router->post('/tables/{table}/import', [StudioImportController::class, 'importData'])
                ->name('studio.import')->where($tableConstraint);
        }
        if (!isset($existingRoutes['GET /studio/tables/{table}/export ' . StudioController::class . '::exportRows'])) {
            $router->get('/tables/{table}/export', [StudioController::class, 'exportRows'])
                ->name('studio.export')->where($tableConstraint);
        }
    }

    /** @param array<string, true> $existingRoutes */
    private static function registerConsoleRoutes(RouterInterface $router, array $existingRoutes): void
    {
        if (!isset($existingRoutes['GET /studio/commands ' . StudioCommandController::class . '::index'])) {
            $router->get('/commands', [StudioCommandController::class, 'index'])->name('studio.commands');
        }
        if (!isset($existingRoutes['POST /studio/commands/run ' . StudioCommandController::class . '::run'])) {
            $router->post('/commands/run', [StudioCommandController::class, 'run'])->name('studio.commands.run');
        }
        if (!isset($existingRoutes['GET /studio/queries ' . StudioQueryController::class . '::index'])) {
            $router->get('/queries', [StudioQueryController::class, 'index'])->name('studio.queries');
        }
        if (!isset($existingRoutes['POST /studio/queries/run ' . StudioQueryController::class . '::run'])) {
            $router->post('/queries/run', [StudioQueryController::class, 'run'])->name('studio.queries.run');
        }
        if (!isset($existingRoutes['POST /studio/queries/transaction/begin ' . StudioQueryController::class . '::beginTransaction'])) {
            $router->post('/queries/transaction/begin', [StudioQueryController::class, 'beginTransaction'])
                ->name('studio.queries.transaction.begin');
        }
        if (!isset($existingRoutes['POST /studio/queries/transaction/commit ' . StudioQueryController::class . '::commitTransaction'])) {
            $router->post('/queries/transaction/commit', [StudioQueryController::class, 'commitTransaction'])
                ->name('studio.queries.transaction.commit');
        }
        if (!isset($existingRoutes['POST /studio/queries/transaction/rollback ' . StudioQueryController::class . '::rollbackTransaction'])) {
            $router->post('/queries/transaction/rollback', [StudioQueryController::class, 'rollbackTransaction'])
                ->name('studio.queries.transaction.rollback');
        }
        if (!isset($existingRoutes['POST /studio/queries/history/clear ' . StudioQueryController::class . '::clearHistory'])) {
            $router->post('/queries/history/clear', [StudioQueryController::class, 'clearHistory'])
                ->name('studio.queries.history.clear');
        }
    }

    /** @param array<string, true> $existingRoutes */
    private static function registerDiagramRoutes(RouterInterface $router, array $existingRoutes): void
    {
        if (!isset($existingRoutes['GET /studio/diagram ' . SchemaDiagramController::class . '::index'])) {
            $router->get('/diagram', [SchemaDiagramController::class, 'index'])->name('studio.diagram');
        }
    }
    private function __construct()
    {
        // Static-only installer, never instantiated.
    }
}
