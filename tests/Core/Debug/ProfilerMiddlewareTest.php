<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Zara\Core\Config\Env;
use Zara\Core\Debug\Profiler\PanelInterface;
use Zara\Core\Debug\Profiler\Profiler;
use Zara\Core\Debug\Profiler\ProfilerMiddleware;
use Zara\Core\Debug\Profiler\Support\QueryTracker;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Http\Request;
use Zara\Core\Http\JsonResponse;
use Zara\Core\Http\Response;
use Zara\Core\Http\ServerRequestFactory;
use Zara\Core\Files\FileNormalizer;
use Zara\Database\Instrumentation\QueryObserverInterface;
use Zara\Database\Instrumentation\QueryObserverRegistry;

$pass = 0;
$fail = 0;

function check(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS: $name\n"; }
    else { $fail++; echo "FAIL: $name\n"; }
}

// --- Test doubles ------------------------------------------------------------

final class StubPanel implements PanelInterface
{
    public function getId(): string { return 'timeline'; }
    public function getLabel(): string { return 'Timeline'; }
    public function getIcon(): string { return 'T'; }
    public function getSummary(): string { return '1ms'; }
    public function getBadgeColor(): string { return 'var(--zdb-ok)'; }
    public function renderContent(): string { return '<p>panel content</p>'; }
}

final class StubQueryObserver implements QueryObserverInterface
{
    public bool $used = false;
    public function record(
        string $sql,
        int $paramCount,
        float $durationMs,
        string $method,
        bool $failed,
        bool $sqlAvailable,
        float $startedAt,
    ): void { $this->used = true; }
}

final class SpyHandler
{
    public bool $called = false;

    public function handle(): Response
    {
        $this->called = true;
        return new Response(
            '<!doctype html><html><head><title>page</title></head><body><p>content</p></body></html>',
            200,
            ['Content-Type' => 'text/html; charset=utf-8']
        );
    }
}

// The middleware only runs when the profiler is enabled: force a dev env and
// restore a disabled profiler afterwards so other tests stay unaffected.
Env::init(true, 'dev');

$profiler   = new Profiler();
$profiler->addPanel(new StubPanel());
$middleware = new ProfilerMiddleware($profiler);

$htmlRequest = new Request(
    queryParams: new Zara\Core\Http\ParameterBag(),
    postParams: new Zara\Core\Http\ParameterBag(),
    serverParams: new Zara\Core\Http\ParameterBag(),
    files: new Zara\Core\Files\FileCollection(),
    cookie: new Zara\Core\Http\ParameterBag(),
    method: new Zara\Core\Http\Method('GET'),
    uri: new Zara\Core\Http\Uri('/courses'),
    headers: new Zara\Core\Http\Headers(),
);

function runMiddleware(ProfilerMiddleware $middleware, object $request, SpyHandler $handler): Response
{
    return $middleware->handle($request, fn() => $handler->handle());
}

// --- Ordinary HTML page: the bar is injected, complete and before </body> ----

$handler = new SpyHandler();
/** @var Response $response */
$response = runMiddleware($middleware, $htmlRequest, $handler);
$html = (string) $response->getBody();

check("handler is called for an ordinary page", $handler->called);
check("debug bar is injected into an ordinary HTML page", str_contains($html, 'id="zdb-root"'));
check("injected bar carries its inline stylesheet", str_contains($html, 'id="zdb-style"'));
check("injected bar carries its script", str_contains($html, 'id="zdb-script"'));
$rootPos = strpos($html, 'id="zdb-root"');
$bodyPos = strrpos($html, '</body>');
$contentPos = strpos($html, '<p>content</p>');
check("bar lands before </body>", $rootPos !== false && $bodyPos !== false && $rootPos < $bodyPos);
check("bar lands after the page content", $rootPos !== false && $contentPos !== false && $contentPos < $rootPos);
check("page content is preserved", str_contains($html, '<p>content</p>'));

// Idempotency: a second pass must not duplicate the bar.
$response = $middleware->handle(
    $htmlRequest,
    fn() => new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8'])
);
check("a second pass does not duplicate the bar", substr_count((string) $response->getBody(), 'id="zdb-root"') === 1);

// --- Excluded surfaces: Studio and Database Admin route names ----------------

foreach ([
    'studio.index'                    => 'Studio page',
    'studio.tables'                   => 'Studio nested page',
    'zara.database_admin.index'       => 'Database Admin page',
    'zara.database_admin.asset.css'   => 'Database Admin asset route',
] as $routeName => $label) {
    $request = $htmlRequest->withAttribute('_route', $routeName);
    $handler = new SpyHandler();
    $response = runMiddleware($middleware, $request, $handler);
    check("$label (route '$routeName') receives no debug bar",
        $handler->called && !str_contains((string) $response->getBody(), 'id="zdb-root"'));
}

// --- BasePath: exclusions hold behind a subdirectory deployment --------------

$factory = new ServerRequestFactory(new FileNormalizer());
$subDirRequest = $factory->createFromArrays(
    server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI'    => '/project/public/admin/database?database=db_test',
        'SCRIPT_NAME'    => '/project/public/index.php',
    ],
    query: ['database' => 'db_test'],
    post: [],
    cookies: [],
    files: [],
);
check("subdirectory request is stripped to the logical path", $subDirRequest->getUri()->getPath() === '/admin/database');

$handler = new SpyHandler();
$response = runMiddleware($middleware, $subDirRequest->withAttribute('_route', 'zara.database_admin.index'), $handler);
check("Database Admin stays excluded behind a subdirectory base path",
    !str_contains((string) $response->getBody(), 'id="zdb-root"'));

// An ordinary route behind the same subdirectory still gets the bar.
$handler = new SpyHandler();
$response = runMiddleware($middleware, $subDirRequest->withAttribute('_route', 'portal.dashboard'), $handler);
check("ordinary route behind a subdirectory still receives the bar",
    str_contains((string) $response->getBody(), 'id="zdb-root"'));

// --- Non-HTML responses never carry the bar ----------------------------------

$jsonHandlerResponse = new JsonResponse(['ok' => true]);
$response = $middleware->handle($htmlRequest, fn() => $jsonHandlerResponse);
check("JSON response is untouched", (string) $response->getBody() === '{"ok":true}');

$redirect = new RedirectResponse('/login');
$response = $middleware->handle($htmlRequest, fn() => $redirect);
check("redirect response keeps an empty body (no bar appended)", (string) $response->getBody() === '');

$css = new Response('body { color: red; }', 200, ['Content-Type' => 'text/css; charset=utf-8']);
$response = $middleware->handle($htmlRequest, fn() => $css);
check("CSS asset is untouched", (string) $response->getBody() === 'body { color: red; }');

$plain = new Response('hello', 200, ['Content-Type' => 'text/plain; charset=utf-8']);
$response = $middleware->handle($htmlRequest, fn() => $plain);
check("plain text response is untouched", (string) $response->getBody() === 'hello');

// --- QueryObserverRegistry is restored after the request ---------------------

$previous = new StubQueryObserver();
QueryObserverRegistry::set($previous);
$response = runMiddleware($middleware, $htmlRequest, new SpyHandler());
check("QueryObserverRegistry is restored after injection", QueryObserverRegistry::current() === $previous);
check("the previous observer was not used by the middleware", !$previous->used);
QueryObserverRegistry::set(null);

// The registry is also restored untouched on an excluded route.
$previous = new StubQueryObserver();
QueryObserverRegistry::set($previous);
$response = runMiddleware(
    $middleware,
    $htmlRequest->withAttribute('_route', 'zara.database_admin.index'),
    new SpyHandler()
);
check("excluded route leaves the QueryObserverRegistry alone", QueryObserverRegistry::current() === $previous);
QueryObserverRegistry::set(null);

// --- Profiler disabled: middleware is a no-op --------------------------------

Env::init(false, 'prod');
$handler = new SpyHandler();
$response = runMiddleware($middleware, $htmlRequest, $handler);
check("disabled profiler leaves the page untouched",
    !str_contains((string) $response->getBody(), 'id="zdb-root"') && $handler->called);

Env::init(true, 'dev');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
