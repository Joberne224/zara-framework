<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Zara\Core\Http\BasePath;

$pass = 0;
$fail = 0;

function check(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS: $name\n"; }
    else { $fail++; echo "FAIL: $name\n"; }
}

// --- fromServer(): install at the root of a domain ---------------------------
$base = BasePath::fromServer([
    'REQUEST_METHOD' => 'GET',
    'SCRIPT_NAME'    => '/index.php',
]);
check("root install: SCRIPT_NAME '/index.php' gives ''", $base === '');

// --- fromServer(): shared hosting, document root above the project ----------
$base = BasePath::fromServer([
    'REQUEST_METHOD' => 'GET',
    'SCRIPT_NAME'    => '/project/public/index.php',
]);
check("subdirectory install: '/project/public/index.php' gives '/project/public'", $base === '/project/public');

$base = BasePath::fromServer([
    'REQUEST_METHOD' => 'GET',
    'SCRIPT_NAME'    => '/project/public/index.php',
    'PATH_INFO'      => '/login',
]);
check("fromServer ignores PATH_INFO and reads SCRIPT_NAME only", $base === '/project/public');

// --- fromServer(): no front controller at the end of SCRIPT_NAME ------------
$base = BasePath::fromServer([
    'REQUEST_METHOD' => 'GET',
    'SCRIPT_NAME'    => '/sub/dir',
]);
check("SCRIPT_NAME without .php keeps its full directory path", $base === '/sub/dir');

// --- fromServer(): CLI context has no base path ------------------------------
$base = BasePath::fromServer([
    'SCRIPT_NAME' => '/home/dev/project/vendor/bin/phpunit',
]);
check("CLI context (no REQUEST_METHOD) gives ''", $base === '');

$base = BasePath::fromServer([]);
check("empty server array gives ''", $base === '');

// --- stripFromPath(): raw request path becomes the logical HTTP path ---------
check(
    "strip '/project/public' from '/project/public/login'",
    BasePath::stripFromPath('/project/public', '/project/public/login') === '/login'
);

check(
    "strip from the root path keeps '/'",
    BasePath::stripFromPath('/project/public', '/project/public') === '/'
);

check(
    "strip with empty base leaves the path untouched",
    BasePath::stripFromPath('', '/login') === '/login'
);

check(
    "PATH_INFO front controller segment is stripped",
    BasePath::stripFromPath('/project/public', '/project/public/index.php/login') === '/login'
);

check(
    "PATH_INFO without base: '/index.php/login' gives '/login'",
    BasePath::stripFromPath('', '/index.php/login') === '/login'
);

check(
    "paths outside the base are left untouched",
    BasePath::stripFromPath('/project/public', '/other/path') === '/other/path'
);

check(
    "empty stripped path is normalized to '/'",
    BasePath::stripFromPath('', '/index.php') === '/'
);

// --- join(): compose the base path onto generated URLs -----------------------
check(
    "join prefixes root-relative paths",
    BasePath::join('/project/public', '/login') === '/project/public/login'
);

check(
    "join with empty base returns the path unchanged",
    BasePath::join('', '/login') === '/login'
);

check(
    "join never prefixes twice",
    BasePath::join('/project/public', '/project/public/login') === '/project/public/login'
);

check(
    "join on the base path itself is a no-op",
    BasePath::join('/project/public', '/project/public') === '/project/public'
);

check(
    "join leaves non-root-relative paths alone",
    BasePath::join('/project/public', 'assets/app.css') === 'assets/app.css'
);

check(
    "join of empty path gives the base with trailing slash",
    BasePath::join('/project/public', '') === '/project/public/'
);

// --- the '/public' segment never leaks from route declarations ---------------
check(
    "logical routes never introduce '/public': strip then join round-trips to the deployment path",
    BasePath::join('/project/public', BasePath::stripFromPath('/project/public', '/project/public/admin/database')) === '/project/public/admin/database'
);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
