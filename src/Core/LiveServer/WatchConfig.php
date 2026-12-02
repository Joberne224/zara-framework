<?php
declare(strict_types=1);

namespace Zara\Core\LiveServer;

/**
 * Immutable live server configuration shared by FileWatcher,
 * SseHandler, and LiveServerCommand.
 */
final class WatchConfig
{
    /**
     * @param list<string> $watchedPaths Absolute paths to watch
     * @param list<string> $extensions   File extensions without the dot (e.g. 'css', 'php')
     */
    public function __construct(
        public readonly string $host,
        public readonly int    $appPort,
        public readonly int    $ssePort,
        public readonly string $documentRoot,
        public readonly array  $watchedPaths,
        public readonly array  $extensions,
        public readonly int    $pollIntervalMs,
        public readonly string $signalPath,
    ) {}

    public static function default(
        string $basePath,
        string $host    = 'localhost',
        int    $appPort = 8000,
        int    $ssePort = 8001,
    ): self {
        return new self(
            host:           $host,
            appPort:        $appPort,
            ssePort:        $ssePort,
            documentRoot:   $basePath . '/public',
            watchedPaths:   array_values(array_filter([
                $basePath . '/app/src',
                $basePath . '/src',
                $basePath . '/resources',
                $basePath . '/public',
                $basePath . '/configuration',
                $basePath . '/zara-framework/src',
            ], 'is_dir')),
            extensions:     ['php', 'css', 'js', 'html', 'twig', 'svg', 'yaml', 'yml'],
            pollIntervalMs: 300,
            signalPath:     sys_get_temp_dir() . '/zara-reload-' . getmypid() . '.sig',
        );
    }
}