<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Zara\Core\Routing\Router;
use Zara\Core\Routing\Loader\YamlRouteLoader;
use Zara\Core\Routing\Exceptions\RouteNotFoundException;

$pass = 0;
$fail = 0;

function check(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS: $name\n"; }
    else { $fail++; echo "FAIL: $name\n"; }
}

// RouteMatcher validates that callable classes exist: the test declares the
// stub controllers it references from the YAML route table below.
final class StubAuthController
{
    public function home(): void {}
    public function login(): void {}
    public function authenticate(): void {}
}

final class StubPortalController
{
    public function dashboard(): void {}
}

final class StubMediaController
{
    public function show(): void {}
}

final class StubDatabaseAdminController
{
    public function stylesheet(): void {}
}

// A route table shaped like the application's: an outer group with no prefix,
// nested groups, middlewares, and named routes — all logical HTTP paths.
$routesFile = tempnam(sys_get_temp_dir(), 'zara_routes_') . '.yaml';
file_put_contents($routesFile, <<<'YAML'
groups:
  - prefix: ''
    routes:
      - path: '/'
        method: GET
        callable: ['StubAuthController', 'home']
        name: home

      - path: '/login'
        method: GET
        callable: ['StubAuthController', 'login']
        name: login

      - path: '/login'
        method: POST
        callable: ['StubAuthController', 'authenticate']
        name: login.submit

    groups:
      - prefix: 'app'
        middlewares:
          - 'Zara\Core\Http\Middleware\AuthMiddleware'
        routes:
          - path: '/'
            method: GET
            callable: ['StubPortalController', 'dashboard']
            name: portal.dashboard

          - path: '/media/{id}'
            method: GET
            callable: ['StubMediaController', 'show']
            name: portal.media.show

      - prefix: 'admin/database'
        routes:
          - path: '/assets/admin.css'
            method: GET
            callable: ['StubDatabaseAdminController', 'stylesheet']
            name: zara.database_admin.asset.css
YAML);

$router = new Router();
(new YamlRouteLoader($router))->load($routesFile);

// --- Logical paths match, whatever the deployment ----------------------------
check("GET /login matches", $router->matchPath('GET', '/login')->getName() === 'login');
check("POST /login matches", $router->matchPath('POST', '/login')->getName() === 'login.submit');
check("nested prefix 'app' composes with '/' inside", $router->matchPath('GET', '/app')->getName() === 'portal.dashboard');
check("deep nested route matches", $router->matchPath('GET', '/app/media/42')->getName() === 'portal.media.show');
check("multi-segment group prefix matches", $router->matchPath('GET', '/admin/database/assets/admin.css')->getName() === 'zara.database_admin.asset.css');

// --- The physical path must NOT be part of the route table anymore ----------
try {
    $router->matchPath('GET', '/project/public/login');
    check("raw physical path no longer matches", false);
} catch (RouteNotFoundException) {
    check("raw physical path no longer matches", true);
}

// --- Middlewares survive the prefix cleanup ----------------------------------
check(
    "nested group middleware is attached",
    in_array('Zara\Core\Http\Middleware\AuthMiddleware', $router->matchPath('GET', '/app')->getMiddlewares(), true)
);
check(
    "outer group without middleware attaches none",
    $router->matchPath('GET', '/login')->getMiddlewares() === []
);

// --- URL generation without a web environment: logical paths only -----------
$savedServer = $_SERVER;
unset($_SERVER['REQUEST_METHOD']);

check("route() generates the logical path", $router->route('login') === '/login');
check("route() generates nested logical paths", $router->route('portal.media.show', ['id' => 42]) === '/app/media/42');
check("route() generates multi-segment logical paths", $router->route('zara.database_admin.asset.css') === '/admin/database/assets/admin.css');

// --- URL generation in a subdirectory deployment -----------------------------
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME']    = '/project/public/index.php';

check(
    "route() composes the deployment base path",
    $router->route('login') === '/project/public/login'
);
check(
    "route() composes the base path on nested routes",
    $router->route('portal.media.show', ['id' => 42]) === '/project/public/app/media/42'
);
check(
    "extra params keep the query string after the base path",
    str_starts_with($router->route('login', ['next' => '/app']), '/project/public/login?next=%2Fapp')
);

// --- URL generation at the root of a domain ----------------------------------
$_SERVER['SCRIPT_NAME'] = '/index.php';

check(
    "root deployment generates base-free URLs",
    $router->route('login') === '/login'
);

// --- No generated URL ever contains a route-declared '/public' segment -------
$names = ['home', 'login', 'login.submit', 'portal.dashboard', 'portal.media.show', 'zara.database_admin.asset.css'];
$leaks = [];
foreach ($names as $name) {
    if (str_contains($router->route($name, ['id' => 7]), '/public')) {
        $leaks[] = $name;
    }
}
check("no generated URL contains '/public' in a root deployment", $leaks === []);

$_SERVER = $savedServer;
unlink($routesFile);
@unlink(substr($routesFile, 0, -5)); // tempnam() file without the .yaml suffix

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
