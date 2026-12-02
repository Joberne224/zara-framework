<?php

declare(strict_types=1);

namespace Zara\Database\Admin;

use InvalidArgumentException;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\Admin\Controller\DatabaseAdminController;

/**
 * Explicit route registrar for Zara's built-in database administration module.
 *
 * Call registerRoutes($router) from the host application's routes file. The
 * module is opt-in and will not expose an administration surface implicitly.
 */
final class AdminModule
{
    public const DEFAULT_PREFIX = '/admin/database';
    public const ROLE_ADMIN = 'admin';
    public const ROLE_ADMIN_ALIAS = 'role_admin';
    public const PERMISSION_ACCESS = 'zara.database_admin.access';
    public const ADMIN_USER_IDS_ENV = 'ZARA_DATABASE_ADMIN_IDS';

    public static function registerRoutes(
        RouterInterface $router,
        string $prefix = self::DEFAULT_PREFIX,
    ): void {
        $prefix = trim($prefix, '/');
        if ($prefix === '' || preg_match('#(^|/)\.\.?(/|$)#', $prefix) === 1) {
            throw new InvalidArgumentException('The database admin route prefix must be a non-empty safe path.');
        }

        $router->group(['prefix' => $prefix], static function (RouterInterface $router): void {
            $controller = DatabaseAdminController::class;
            $router->get('/', [$controller, 'index'])->name('zara.database_admin.index');
            $router->post('/databases', [$controller, 'createDatabase'])->name('zara.database_admin.database.create');
            $router->post('/databases/drop', [$controller, 'dropDatabase'])->name('zara.database_admin.database.drop');
            $router->post('/tables', [$controller, 'createTable'])->name('zara.database_admin.table.create');
            $router->post('/tables/drop', [$controller, 'dropTable'])->name('zara.database_admin.table.drop');
            $router->post('/columns', [$controller, 'addColumn'])->name('zara.database_admin.column.create');
            $router->post('/columns/drop', [$controller, 'dropColumn'])->name('zara.database_admin.column.drop');
            $router->get('/assets/admin.css', [$controller, 'stylesheet'])->name('zara.database_admin.asset.css');
            $router->get('/assets/admin.js', [$controller, 'script'])->name('zara.database_admin.asset.js');
        });
    }

    private function __construct()
    {
    }
}
