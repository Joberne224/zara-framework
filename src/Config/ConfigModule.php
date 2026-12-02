<?php

declare(strict_types=1);

namespace Zara\Config;

use Zara\Config\Editor\EnvFile;
use Zara\Config\Editor\EnvSchema;
use Zara\Config\Editor\EnvValidator;
use Zara\Config\Http\ConfigController;
use Zara\Container\Container;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\Studio\Http\StudioGate;

/**
 * Config's installation, entirely inside the framework — the same contract as
 * Studio: environment editing lives inside Studio and uses its session,
 * permission model, templates, and navigation in development environments.
 * Outside dev the services are never defined and the routes are never
 * registered, so a production deployment has no Config surface at all.
 *
 */
final class ConfigModule
{
    public const ROUTE_PREFIX = 'config';

    public static function register(Container $container, bool $debug): void
    {
        self::registerServices($container);
        self::registerRoutes($container->get(RouterInterface::class));
    }

    private static function registerServices(Container $container): void
    {
        $projectRoot = (string) $container->getParameter('root');

        $container->define(EnvFile::class, [
            'callable' => EnvFile::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => ['path' => $projectRoot . '/.env'],
        ]);

        $container->define(EnvSchema::class, [
            'callable' => EnvSchema::class,
            'scope' => 'singleton',
            'public' => false,
        ]);

        $container->define(EnvValidator::class, [
            'callable' => EnvValidator::class,
            'scope' => 'singleton',
            'public' => false,
            'arguments' => ['@' . EnvSchema::class],
        ]);

        $container->define(ConfigController::class, [
            'callable' => ConfigController::class,
            'scope' => 'singleton',
            'public' => true,
            'arguments' => [
                'gate' => '@' . StudioGate::class,
                'file' => '@' . EnvFile::class,
                'schema' => '@' . EnvSchema::class,
                'validator' => '@' . EnvValidator::class,
                'csrf' => '@' . CsrfTokenManagerInterface::class,
                'session' => '@' . SessionInterface::class,
                'router' => '@' . RouterInterface::class,
                'connections' => '@' . StudioConnectionManager::class,
                'view' => '@Zara\\Studio\\Http\\StudioView',
            ],
        ]);
    }

    private static function registerRoutes(RouterInterface $router): void
    {
        $routes = [
            'legacy' => false,
            'legacyLogin' => false,
            'index' => false,
            'update' => false,
            'create' => false,
            'restore' => false,
            'delete' => false,
            'toggle' => false,
        ];
        foreach ($router->getRoutes() as $route) {
            $method = $route['method'];
            $path = $route['path'];
            $handler = (string) $route['handler'];
            $routes['legacy'] = $routes['legacy'] || ($method === 'GET' && $path === '/config');
            $routes['legacyLogin'] = $routes['legacyLogin'] || ($method === 'GET' && $path === '/config/login');
            $routes['index'] = $routes['index'] || ($handler === ConfigController::class . '::index' && $method === 'GET' && $path === '/studio/environment');
            $routes['update'] = $routes['update'] || ($handler === ConfigController::class . '::update' && $method === 'POST' && $path === '/studio/environment/values');
            $routes['create'] = $routes['create'] || ($handler === ConfigController::class . '::create' && $method === 'POST' && $path === '/studio/environment/values/create');
            $routes['restore'] = $routes['restore'] || ($handler === ConfigController::class . '::restore' && $method === 'POST' && $path === '/studio/environment/restore');
            $routes['delete'] = $routes['delete'] || ($handler === ConfigController::class . '::delete' && $method === 'POST' && $path === '/studio/environment/values/delete');
            $routes['toggle'] = $routes['toggle'] || ($handler === ConfigController::class . '::toggle' && $method === 'POST' && $path === '/studio/environment/values/toggle');
        }

        $router->group(['prefix' => self::ROUTE_PREFIX], static function (RouterInterface $router) use ($routes): void {
            if (!$routes['legacy']) {
                $router->get('/', [ConfigController::class, 'legacyRedirect'])->name('config.index');
            }
            if (!$routes['legacyLogin']) {
                $router->get('/login', [ConfigController::class, 'legacyRedirect'])->name('config.login');
            }
        });

        $router->group([
            'prefix' => 'studio',
            'middlewares' => [StudioGate::class],
        ], static function (RouterInterface $router) use ($routes): void {
            if (!$routes['index']) {
                $router->get('/environment', [ConfigController::class, 'index'])->name('studio.environment');
            }
            if (!$routes['update']) {
                $router->post('/environment/values', [ConfigController::class, 'update'])->name('studio.environment.update');
            }
            if (!$routes['create']) {
                $router->post('/environment/values/create', [ConfigController::class, 'create'])->name('studio.environment.create');
            }
            if (!$routes['restore']) {
                $router->post('/environment/restore', [ConfigController::class, 'restore'])->name('studio.environment.restore');
            }
            if (!$routes['delete']) {
                $router->post('/environment/values/delete', [ConfigController::class, 'delete'])->name('studio.environment.delete');
            }
            if (!$routes['toggle']) {
                $router->post('/environment/values/toggle', [ConfigController::class, 'toggle'])->name('studio.environment.toggle');
            }
        });
    }

    private function __construct()
    {
        // Static-only installer, never instantiated.
    }
}
