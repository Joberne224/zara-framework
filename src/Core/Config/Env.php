<?php
declare(strict_types=1);

namespace Zara\Core\Config;

/**
 * Source unique de vérité pour l'environnement et le mode debug.
 */
final class Env
{
    private static ?bool   $debugMode = null;
    private static ?string $environment = null;

    public static function init(?bool $debug = null, ?string $env = null): void
    {
        self::$environment = $env ?? self::readVariable('APP_ENV') ?? 'prod';
        $isDevelopment = self::isDevelopmentEnvironment(self::$environment);

        if ($debug !== null) {
            self::$debugMode = $debug && $isDevelopment;
            return;
        }

        $rawDebug = self::readVariable('APP_DEBUG');
        if ($rawDebug !== null) {
            $configuredDebug = filter_var($rawDebug, FILTER_VALIDATE_BOOLEAN);
        } else {
            $configuredDebug = true;
        }

        self::$debugMode = $isDevelopment && $configuredDebug;
    }

    public static function isDebug(): bool
    {
        if (self::$debugMode === null) {
            self::init();
        }

        return self::$debugMode;
    }

    public static function getEnv(): string
    {
        if (self::$environment === null) {
            self::init();
        }

        return self::$environment;
    }

    /** True when APP_ENV is one of dev|development|local, regardless of APP_DEBUG. */
    public static function isDevelopment(): bool
    {
        if (self::$environment === null) {
            self::init();
        }

        return self::isDevelopmentEnvironment((string) self::$environment);
    }

    /** Profiler data is collected only in an explicitly enabled dev environment. */
    public static function isProfilerEnabled(): bool
    {
        return self::isDebug();
    }

    /**
     * A raw environment value, or null when unset/empty. Framework internals
     * that must not go through the application's parameter bag (Studio's
     * credential, which no application is supposed to know about) read it here.
     */
    public static function raw(string $name): ?string
    {
        return self::readVariable($name);
    }

    /**
     * getenv() first, then $_ENV/$_SERVER — the same precedence as
     * ParameterBag::resolveEnv(). With the usual variables_order=GPCS the server
     * environment never reaches $_ENV or $_SERVER, and phpdotenv — blind to it
     * for the same reason — copies the .env file into both. Reading only the
     * superglobals would therefore let a deployment that sets APP_ENV=prod
     * outside the file boot as a development environment.
     */
    private static function readVariable(string $name): ?string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? false;
        }

        return ($value === false || $value === '') ? null : (string) $value;
    }

    private static function isDevelopmentEnvironment(string $environment): bool
    {
        return in_array(strtolower(trim($environment)), ['dev', 'development', 'local'], true);
    }
}
