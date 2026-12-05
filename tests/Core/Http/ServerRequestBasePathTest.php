<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Zara\Core\Http\ServerRequestFactory;
use Zara\Core\Files\FileNormalizer;

$pass = 0;
$fail = 0;

function check(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS: $name\n"; }
    else { $fail++; echo "FAIL: $name\n"; }
}

$factory = new ServerRequestFactory(new FileNormalizer());

// --- Shared-hosting install: raw URI carries the physical front-controller path
$request = $factory->createFromArrays(
    server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI'    => '/project/public/login?next=/app',
        'SCRIPT_NAME'    => '/project/public/index.php',
    ],
    query: ['next' => '/app'],
    post: [],
    cookies: [],
    files: [],
);

check("URI path is stripped to the logical route path", $request->getUri()->getPath() === '/login');
check("query string is preserved", $request->getUri()->getQuery() === 'next=/app');
check("basePath is exposed on the request", $request->getBasePath() === '/project/public');

// --- Root install: nothing to strip
$request = $factory->createFromArrays(
    server: [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI'    => '/login',
        'SCRIPT_NAME'    => '/index.php',
    ],
    query: [],
    post: [],
    cookies: [],
    files: [],
);

check("root install keeps '/'-rooted paths as-is", $request->getUri()->getPath() === '/login');
check("root install has an empty base path", $request->getBasePath() === '');

// --- PATH_INFO style front controller URL
$request = $factory->createFromArrays(
    server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI'    => '/project/public/index.php/app/media/42',
        'SCRIPT_NAME'    => '/project/public/index.php',
    ],
    query: [],
    post: [],
    cookies: [],
    files: [],
);

check("PATH_INFO URLs are stripped to the logical path", $request->getUri()->getPath() === '/app/media/42');

// --- Root install hitting the domain root
$request = $factory->createFromArrays(
    server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI'    => '/',
        'SCRIPT_NAME'    => '/index.php',
    ],
    query: [],
    post: [],
    cookies: [],
    files: [],
);

check("domain root request keeps '/'", $request->getUri()->getPath() === '/');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
