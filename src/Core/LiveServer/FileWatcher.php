<?php

declare(strict_types=1);

namespace Zara\Core\LiveServer;

use Closure;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Checks file contents on each tick.
 * When a change is detected, updates ChangeSignal and optionally calls
 * the $onChange callback with the changed file's path.
 *
 * Runs in LiveServerCommand's main process in an intentionally blocking loop.
 */
final class FileWatcher
{
    /** @var array<string, string> content fingerprint per absolute path */
    private array $previousFingerprints = [];
    private bool $hasInitialScan = false;

    /**
     * @param Closure(string): void|null $onChange Called with the changed file's absolute path
     */
    public function __construct(
        private readonly WatchConfig  $config,
        private readonly ChangeSignal $signal,
        private readonly ?Closure     $onChange = null,
    ) {}

    public function watch(): never
    {
        while (true) {
            $this->tick();
            usleep($this->config->pollIntervalMs * 1000);
        }
    }

    private function tick(): void
    {
        clearstatcache();

        [$currentFingerprints, $changedFile, $changedType] = $this->scan();

        $isFirstRun = !$this->hasInitialScan;

        if (!$isFirstRun && $currentFingerprints !== $this->previousFingerprints) {
            $this->signal->touch($changedType);
            if ($this->onChange !== null && $changedFile !== null) {
                ($this->onChange)($changedFile);
            }
        }

        $this->previousFingerprints = $currentFingerprints;
        $this->hasInitialScan = true;
    }

    /**
     * @return array{array<string,string>, string|null, string}  [fingerprints, changedFile, type]
     */
    private function scan(): array
    {
        $fingerprints = [];
        $changedFile = null;
        $changedType = 'css';

        foreach ($this->config->watchedPaths as $watchedPath) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($watchedPath, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }

                $ext = strtolower($file->getExtension());

                if (!in_array($ext, $this->config->extensions, strict: true)) {
                    continue;
                }

                $pathname = $file->getPathname();
                $fingerprint = hash_file('sha256', $pathname);
                if ($fingerprint === false) {
                    if (!is_file($pathname)) {
                        continue;
                    }

                    throw new \RuntimeException("Unable to read watched file: {$pathname}");
                }

                if (
                    ($this->hasInitialScan && !isset($this->previousFingerprints[$pathname]))
                    || (
                        isset($this->previousFingerprints[$pathname])
                        && $this->previousFingerprints[$pathname] !== $fingerprint
                    )
                ) {
                    $changedFile ??= $pathname;
                    if ($ext !== 'css') {
                        $changedType = 'full';
                    }
                }

                $fingerprints[$pathname] = $fingerprint;
            }
        }

        foreach ($this->previousFingerprints as $pathname => $_fingerprint) {
            if (isset($fingerprints[$pathname])) {
                continue;
            }

            $changedFile ??= $pathname;
            if (strtolower(pathinfo($pathname, PATHINFO_EXTENSION)) !== 'css') {
                $changedType = 'full';
            }
        }

        ksort($fingerprints);

        return [$fingerprints, $changedFile, $changedType];
    }
}