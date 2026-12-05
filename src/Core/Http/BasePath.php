<?php

declare(strict_types=1);

namespace Zara\Core\Http;

/**
 * Resolves the deployment base path of the application.
 *
 * When the web server's document root sits above the project (shared hosting
 * behind http://example.com/project/public/index.php), the raw REQUEST_URI
 * contains the physical path to the front controller. That path is a fact of
 * the deployment, never a part of the application's HTTP routes: routes are
 * declared with logical paths only ('/', '/login', '/admin').
 *
 * BasePath derives the deployment prefix from the server environment
 * (SCRIPT_NAME), strips it from incoming request paths before matching, and
 * composes it back onto generated URLs. It is computed at runtime from the
 * SAPI environment — never from route definitions — so the same route table
 * serves an install at the domain root and an install in a subdirectory.
 */
final class BasePath
{
    private function __construct()
    {
        // Static-only helper.
    }

    /**
     * Derives the deployment base path from server variables.
     *
     * Returns '' when the front controller is at the document root (or when
     * running from a CLI context, where no web base path exists).
     *
     * @param array<string, mixed> $server
     */
    public static function fromServer(array $server): string
    {
        // A web base path only exists in a web SAPI context. CLI scripts
        // (console commands, test runners) have no deployment prefix, and
        // their SCRIPT_NAME points at the script itself.
        if (!isset($server['REQUEST_METHOD'])) {
            return '';
        }

        $script = (string) ($server['SCRIPT_NAME'] ?? '');

        if ($script === '' || $script[0] !== '/') {
            return '';
        }

        // Drop the front controller file name: '/project/public/index.php'
        // installs the application under '/project/public'.
        if (str_ends_with(strtolower($script), '.php')) {
            $script = substr($script, 0, (int) strrpos($script, '/'));
        }

        return rtrim($script, '/');
    }

    /**
     * Removes the deployment base path (and a leading '/index.php' PATH_INFO
     * segment) from a raw request path, returning the logical HTTP path that
     * routes are declared with.
     */
    public static function stripFromPath(string $basePath, string $requestPath): string
    {
        $path = $requestPath;

        if ($basePath !== ''
            && (str_starts_with($path, $basePath . '/') || $path === $basePath)
        ) {
            $path = substr($path, strlen($basePath));
        }

        // Front-controller URLs of the form /base/index.php/login.
        if (preg_match('#^/index\.php(/|$)#i', $path) === 1) {
            $path = substr($path, strlen('/index.php'));
        }

        return $path === '' ? '/' : $path;
    }

    /**
     * Composes the deployment base path onto a root-relative path ('/login'
     * becomes '/project/public/login'); returns the path unchanged when there
     * is no base path, when the path is already absolute under the base, or
     * when the path is not root-relative.
     */
    public static function join(string $basePath, string $path): string
    {
        if ($basePath === '') {
            return $path === '' ? '/' : $path;
        }

        if ($path === '') {
            return $basePath . '/';
        }

        if (!str_starts_with($path, '/')) {
            return $path;
        }

        if ($path === $basePath || str_starts_with($path, $basePath . '/')) {
            return $path;
        }

        return $basePath . $path;
    }
}
