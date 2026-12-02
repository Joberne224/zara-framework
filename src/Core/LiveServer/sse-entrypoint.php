<?php

/**
 * Router script for `php -S <host>:<ssePort> sse-entrypoint.php`.
 *
 * Started by LiveServerCommand via proc_open() with these environment variables:
 *   ZARA_AUTOLOAD    → absolute path to vendor/autoload.php
 *   ZARA_SIGNAL_PATH → absolute path to the signal file
 */

declare(strict_types=1);

// The cli-server SAPI (php -S) does not copy process environment variables
// into $_SERVER for the router script; it only contains the request's CGI
// fields. Use getenv() instead, which can read the environment passed through
// proc_open(). Note that getenv() returns false, not null, for missing values,
// so use explicit comparisons rather than the null coalescing operator.
$autoload = getenv('ZARA_AUTOLOAD');

if ($autoload === false || $autoload === '' || !file_exists($autoload)) {
    http_response_code(500);
    echo "Zara Live Server: autoloader not found ({$autoload})";
    exit(1);
}

require_once $autoload;

use Zara\Core\LiveServer\ChangeSignal;
use Zara\Core\LiveServer\SseHandler;

$signalPath = getenv('ZARA_SIGNAL_PATH');

if ($signalPath === false || $signalPath === '') {
    http_response_code(500);
    echo 'Zara Live Server: signal path not found.';
    exit(1);
}

(new SseHandler(new ChangeSignal($signalPath)))->handle();