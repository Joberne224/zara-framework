<?php

declare(strict_types=1);

namespace Zara\Studio\Migrations;

use Zara\Container\Container;
use Zara\Core\Config\Env;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\DatabaseInterface;
use Zara\Database\Migrations\Internal\MigrationClassResolver;
use Zara\Database\Migrations\Internal\MigrationFileScanner;
use Zara\Database\Migrations\Internal\MigrationRepository;
use Zara\Database\Migrations\MigrationRunner;
use Zara\Database\Schema\Schema;
use Zara\Studio\Http\StudioGate;
use Zara\Studio\Database\StudioConnectionManager;

/**
 * Installation of the Migrations dashboard, entirely inside the framework —
 * the same contract as StudioModule: a static installer called by the
 * bootstrap in a development environment only, after StudioModule has
 * registered Studio's services and routes. It adds no login, no template
 * engine and no credential of its own: every gate, view and CSRF service it
 * uses is Studio's, so the page disappears together with Studio outside dev.
 *
 * The only framework service it resolves is MigrationRunner — the same one
 * the migrate / migrate:rollback console commands inject — plus a
 * MigrationFileScanner pointed at the project's database/migrations
 * directory, built here so the module makes no assumption about how (or
 * whether) the kernel registers one.
 *
 * Fix applied: the original design mounted a standalone module at /migrations
 * with its own gate, login page and template engine. The dashboard is now a
 * Studio page under /studio/migrations instead: one login, one session, one
 * place where the developer inspects a project, and no second copy of the
 * Studio service graph to keep in sync.
 */
final class MigrationsModule
{
    public static function register(Container $container): void
    {
        self::registerServices($container);
        self::registerRoutes($container->get(RouterInterface::class));
    }

    private static function registerServices(Container $container): void
    {
        $projectRoot = (string) $container->getParameter('root');
        $migrationsPath = $projectRoot . '/database/migrations';
        $stubPath = dirname(__DIR__, 2) . '/stubs/migration.plain.stub';

        // The application's migration namespace, the same one
        // MigrationClassResolver reconstructs class names from. make:migration
        // reads it from the app's own configuration; from here the only
        // environment-visible source is APP_NAMESPACE, defaulting to App.
        $appNamespace = (string) (Env::raw('APP_NAMESPACE') ?? 'App');
        $migrationConfig = $container->hasParameter('migrations')
            ? $container->getParameter('migrations')
            : [];
        if (!is_array($migrationConfig)) {
            throw new \LogicException('Container parameter "migrations" must be an array.');
        }
        $migrationTable = $migrationConfig['table'] ?? MigrationRepository::DEFAULT_TABLE;
        if (!is_string($migrationTable)) {
            throw new \LogicException('Container parameter "migrations.table" must be a string.');
        }

        // Schema needs a driver-specific grammar, so it cannot be resolved by
        // ordinary constructor autowiring. Build it from the active database
        // connection, keeping the migration runner on the same dialect.
        $container->define(Schema::class, [
            'callable' => Schema::class . '::forDatabase',
            'scope' => 'singleton',
            'public' => false,
            'arguments' => ['@' . DatabaseInterface::class],
        ]);

        // MigrationRunner's collaborators need project-specific paths and
        // namespace values; those cannot be filled by plain autowiring.
        $container->define(MigrationFileScanner::class, [
            'callable' => MigrationFileScanner::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => ['migrationsPath' => $migrationsPath],
        ]);

        $container->define(MigrationClassResolver::class, [
            'callable' => MigrationClassResolver::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                'migrationNamespace' => $appNamespace . '\\Database\\Migrations',
                'migrationsPath' => $migrationsPath,
            ],
        ]);

        $container->define(MigrationRepository::class, [
            'callable' => MigrationRepository::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                'db' => '@' . DatabaseInterface::class,
                'schema' => '@' . Schema::class,
                'table' => $migrationTable,
            ],
        ]);

        $container->define('Zara\\Studio\\Migrations\\StudioMigrationFileScanner', [
            'callable' => MigrationFileScanner::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => ['migrationsPath' => $migrationsPath],
        ]);

        $container->define(AppliedMigrations::class, [
            'callable' => AppliedMigrations::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                '@' . DatabaseInterface::class,
                '@Zara\\Studio\\Migrations\\StudioMigrationFileScanner',
                'table' => $migrationTable,
            ],
        ]);

        $container->define(MigrationSkeleton::class, [
            'callable' => MigrationSkeleton::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => [
                'migrationsPath' => $migrationsPath,
                'stubPath' => $stubPath,
                'namespace' => $appNamespace . '\\Database\\Migrations',
            ],
        ]);

        $container->define(MigrationsController::class, [
            'callable' => MigrationsController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'connections' => '@' . StudioConnectionManager::class,
                'runner' => '@' . MigrationRunner::class,
                'status' => '@' . AppliedMigrations::class,
                'generator' => '@' . MigrationSkeleton::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'view' => '@Zara\\Studio\\Http\\StudioView',
            ],
        ]);
    }

    private static function registerRoutes(RouterInterface $router): void
    {
        $registered = false;
        foreach ($router->getRoutes() as $route) {
            if ((string) $route['handler'] === MigrationsController::class . '::index') {
                // A route cache built after this module was first installed
                // already contains its route table: register nothing twice.
                $registered = true;
            }
        }
        if ($registered) {
            return;
        }

        $router->group([
            'prefix' => 'studio',
            'middlewares' => [StudioGate::class],
        ], static function (RouterInterface $router): void {
            $router->get('/migrations', [MigrationsController::class, 'index'])
                ->name('studio.migrations');

            $router->post('/migrations/run', [MigrationsController::class, 'run'])
                ->name('studio.migrations.run');

            $router->post('/migrations/rollback', [MigrationsController::class, 'rollback'])
                ->name('studio.migrations.rollback');

            $router->post('/migrations/generate', [MigrationsController::class, 'generate'])
                ->name('studio.migrations.generate');
        });
    }

    private function __construct()
    {
        // Static-only installer, never instantiated.
    }
}
