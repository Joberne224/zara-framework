<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use InvalidArgumentException;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\View\Engine\TemplateEngineConfig;

/**
 * Locates Studio's framework-owned templates and project-local runtime files.
 */
final class StudioResources
{
    public static function viewsPath(): string
    {
        return dirname(__DIR__) . '/Resources/views/';
    }

    public static function viewCachePath(string $projectRoot): string
    {
        return self::cacheRoot($projectRoot) . '/views';
    }

    public static function schemaCachePath(string $projectRoot): string
    {
        return self::cacheRoot($projectRoot) . '/schema';
    }

    public static function credentialsPath(string $projectRoot): string
    {
        $root = realpath($projectRoot);
        if ($root === false || !is_dir($root)) {
            throw new InvalidArgumentException('Studio credentials require an existing project root.');
        }

        return rtrim($root, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'credentials.php';
    }

    public static function engineConfig(
        RouterInterface $router,
        string $cachePath,
        string $projectRoot,
        bool $debug,
    ): TemplateEngineConfig {
        return new TemplateEngineConfig(
            basePath: self::viewsPath(),
            cachePath: $cachePath,
            projectRoot: $projectRoot,
            router: $router,
            baseUrl: null,
            allowedExtensions: ['html'],
            debug: $debug,
        );
    }

    private static function cacheRoot(string $projectRoot): string
    {
        $root = realpath($projectRoot);
        if ($root === false || !is_dir($root)) {
            throw new InvalidArgumentException('Studio cache requires an existing project root.');
        }

        return rtrim($root, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'cache'
            . DIRECTORY_SEPARATOR . 'zara'
            . DIRECTORY_SEPARATOR . 'studio';
    }

    private function __construct()
    {
        // Static-only helper, never instantiated.
    }
}
