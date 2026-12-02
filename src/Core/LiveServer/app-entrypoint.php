<?php

declare(strict_types=1);

$documentRoot = getenv('ZARA_DOCUMENT_ROOT');
$resolvedRoot = is_string($documentRoot) ? realpath($documentRoot) : false;

if ($resolvedRoot === false || !is_dir($resolvedRoot)) {
    http_response_code(500);
    echo 'Zara Live Server: document root not found.';
    exit;
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (!is_string($requestPath)) {
    http_response_code(400);
    exit;
}

$decodedPath = rawurldecode($requestPath);

if (str_contains($decodedPath, "\0")) {
    http_response_code(400);
    exit;
}

$requestedFile = realpath($resolvedRoot . DIRECTORY_SEPARATOR . ltrim($decodedPath, '/'));

if (
    $requestedFile !== false
    && str_starts_with($requestedFile, $resolvedRoot . DIRECTORY_SEPARATOR)
    && is_file($requestedFile)
) {
    return false;
}

$indexFile = $resolvedRoot . DIRECTORY_SEPARATOR . 'index.php';

if (!is_file($indexFile)) {
    http_response_code(500);
    echo 'Zara Live Server: application entrypoint not found.';
    exit;
}

$_SERVER['REQUEST_NAME'] = '/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';

require $indexFile;
