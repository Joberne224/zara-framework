<?php

declare(strict_types=1);

namespace Zara\Core\LiveServer;

/**
 * Shared signal file between FileWatcher (writer) and SseHandler (reader).
 *
 * Format: "{microtime}:{type}", e.g. "1717000000.123456:css"
 *
 * The 'css' type reloads stylesheets only.
 * Any other type triggers a full page reload.
 */
final class ChangeSignal
{
    public function __construct(private readonly string $path) {}

    public function touch(string $type = 'full'): void
    {
        if (file_put_contents($this->path, microtime(true) . ':' . $type, LOCK_EX) === false) {
            throw new \RuntimeException("Unable to write live reload signal: {$this->path}");
        }
    }

    public function read(): string
    {
        if (!file_exists($this->path)) {
            return '';
        }

        $signal = file_get_contents($this->path);
        if ($signal === false) {
            throw new \RuntimeException("Unable to read live reload signal: {$this->path}");
        }

        return $signal;
    }

    public function extractType(string $signal): string
    {
        return explode(':', $signal, 2)[1] ?? 'full';
    }

    public function getPath(): string
    {
        return $this->path;
    }
}