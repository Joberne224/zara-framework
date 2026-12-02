<?php

declare(strict_types=1);

namespace Zara\Config\Http;

use InvalidArgumentException;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\View\Engine\TemplateEngineConfig;

/**
 * Locates Config's framework-owned templates and project-local runtime
 * caches — the same contract as StudioResources, so the two modules compile
 * their views the same way and never share a cache directory.
 */
final class ConfigResources
{
    public static function viewsPath(): string
    {
        return dirname(__DIR__) . '/Resources/views/';
    }

    public static function viewCachePath(string $projectRoot): string
    {
        return self::cacheRoot($projectRoot) . '/views';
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
            throw new InvalidArgumentException('Config cache requires an existing project root.');
        }

        return rtrim($root, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'cache'
            . DIRECTORY_SEPARATOR . 'zara'
            . DIRECTORY_SEPARATOR . 'config';
    }

    private function __construct()
    {
        // Static-only helper, never instantiated.
    }
}
