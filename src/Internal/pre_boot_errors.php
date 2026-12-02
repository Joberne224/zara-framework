<?php
declare(strict_types=1);

use Zara\Core\Error\ErrorHandler;

/**
 * Enables the error handler as early as possible, before the framework boots.
 *
 * Composer loads this file through the "autoload.file" entry of Zara's own
 * composer.json ("src/Internalpre_boot_errors.php"). Application built on
 * the framework have nothing to configure.
 */

if (!defined('ZARA_SYSTEM_ERRORS_LOADED')) {

    define('ZARA_SYSTEM_ERRORS_LOADED', true);

    /*
     * Reads a boolean from a string the way a .env file or the environment
     * spells it: "true", "1", "on", "yes" / "false", "0", "off", "no".
     * Returns null when the value is absent or not a recognizable boolean, so
     * the caller can fall back instead of guessing.
     */
    $parseBool = static function (mixed $value): ?bool {
        if (!is_string($value)) {
            return null;
        }

        return filter_var(trim($value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    };

    /* Reads one process environment variable; null only when it is not defined ("0" is a value). */
    $readProcessEnv = static function (string $name): ?string {
        $value = getenv($name);

        return $value === false ? null : $value;
    };

    /*
     * Reads one .env value, including quotes, export prefixes and comments.
     * When a name is defined several times, the last definition wins (as in Dotenv).
     */
    $readEnvValue = static function (string $content, string $name): ?string {
        $found = null;

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?' . preg_quote($name, '/') . '\s*=\s*(.*)$/', $line, $m) !== 1) {
                continue;
            }

            $raw = trim($m[1]);

            if ($raw !== '' && ($raw[0] === '"' || $raw[0] === "'")) {
                // Quoted: keep what is inside the quotes (a backslash escapes the next character).
                $quote = $raw[0];
                $length = strlen($raw);
                $closing = false;

                for ($i = 1; $i < $length; $i++) {
                    if ($raw[$i] === '\\') {
                        $i++;
                    } elseif ($raw[$i] === $quote) {
                        $closing = $i;
                        break;
                    }
                }

                $raw = $closing === false ? substr($raw, 1) : substr($raw, 1, $closing - 1);
            } else {
                // Unquoted: an inline comment starts at " #".
                $raw = preg_replace('/\s+#.*$/', '', $raw) ?? $raw;
            }

            $found = $raw;
        }

        return $found;
    };

    // Process environment takes precedence over .env, matching Dotenv::createImmutable().
    $preBootEnvironment = $_SERVER['APP_ENV'] ?? $readProcessEnv('APP_ENV');
    $preBootRawDebug = $_SERVER['APP_DEBUG'] ?? $readProcessEnv('APP_DEBUG');

    /*
     * Project root: the install path of Composer's root package. It does not
     * depend on how deep this file sits, nor on where the vendor dir lives.
     */
    $rootDir = null;

    if (class_exists(\Composer\InstalledVersions::class)) {
        $installPath = \Composer\InstalledVersions::getRootPackage()['install_path'] ?? null;
        $rootDir = is_string($installPath) ? (realpath($installPath) ?: null) : null;
    }

    if ($rootDir !== null) {
        $file = $rootDir . '/.env';

        if (file_exists($file) && is_readable($file)) {

            $content = @file_get_contents($file);

            if ($content !== false) {
                // A UTF-8 BOM can only start the file.
                if (str_starts_with($content, "\xEF\xBB\xBF")) {
                    $content = substr($content, 3);
                }

                $preBootEnvironment ??= $readEnvValue($content, 'APP_ENV');
                $preBootRawDebug ??= $readEnvValue($content, 'APP_DEBUG');
            }

        }
    }

    $environment = strtolower(trim((string) ($preBootEnvironment ?? 'prod')));
    $isDevelopment = in_array($environment, ['dev', 'development', 'local'], true);
    $configuredDebug = $preBootRawDebug === null
        ? true
        : ($parseBool((string) $preBootRawDebug) ?? false);
    $preBootDebug = $isDevelopment && $configuredDebug;

    ErrorHandler::create($preBootDebug)->register();
}