<?php

declare(strict_types=1);

namespace Zara\Config\Editor;

use Zara\Config\Exceptions\EnvWriteException;

/**
 * Reads and rewrites the project's .env file while preserving its comments,
 * blank lines, order, and quoting. Every write is atomic (temp file + rename)
 * and leaves a timestamped backup; only the MAX_BACKUPS most recent survive.
 */
final class EnvFile
{
    private const BACKUP_PATTERN = '/^\.env\.backup-(\d{4}-\d{2}-\d{2}-\d{6})$/';
    private const MAX_BACKUPS = 5;

    private const DEFAULT_CONTENT = "APP_DEBUG=true\nAPP_ENV=dev\n";

    public function __construct(private readonly string $path)
    {
    }

    /**
     * Check if the .env file exists.
     */
    public function fileExists(): bool
    {
        return is_file($this->path);
    }

    /**
     * Validate the .env file and return its status.
     * Returns one of: 'missing', 'valid', 'unreadable', 'malformed'
     */
    public function validateFile(): string
    {
        if (!is_file($this->path)) {
            return 'missing';
        }

        $content = file_get_contents($this->path);
        if ($content === false) {
            return 'unreadable';
        }

        // Try to parse the file
        try {
            $this->lines();
            $this->entries();
            return 'valid';
        } catch (EnvWriteException) {
            return 'malformed';
        }
    }

    /**
     * Initialize the .env file with default values if it doesn't exist.
     * Returns true if file was created, false if it already existed.
     */
    public function initialize(): bool
    {
        if ($this->fileExists()) {
            return false;
        }

        $this->atomicWrite(self::DEFAULT_CONTENT);
        return true;
    }

    /**
     * @return list<array{key: string, value: string, commented: bool}>
     */
    public function entries(): array
    {
        $entries = [];
        $lineNumber = 0;
        foreach ($this->lines() as $line) {
            $lineNumber++;
            if (preg_match('/^\s*#\s*@?\s*([A-Za-z_][A-Za-z0-9_]*)\s*=(.*)$/', $line, $m) === 1) {
                $entries[] = ['key' => $m[1], 'value' => trim($m[2]), 'commented' => true, 'line' => $lineNumber];
                continue;
            }
            if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=(.*)$/', $line, $m) === 1) {
                $entries[] = ['key' => $m[1], 'value' => trim($m[2]), 'commented' => false, 'line' => $lineNumber];
            }
        }

        return $entries;
    }

    /**
     * Get a specific entry by key with line information.
     * @return array{key: string, value: string, commented: bool, line: int, rawLine: string} or null
     */
    public function getEntry(string $key): ?array
    {
        $lines = $this->lines();
        foreach ($lines as $lineNumber => $line) {
            $actualLineNumber = $lineNumber + 1;
            if (preg_match('/^\s*#\s*@?\s*(' . preg_quote($key, '/') . ')\s*=(.*)$/', $line, $m) === 1) {
                return [
                    'key' => $m[1],
                    'value' => trim($m[2]),
                    'commented' => true,
                    'line' => $actualLineNumber,
                    'rawLine' => $line,
                ];
            }
            if (preg_match('/^\s*(' . preg_quote($key, '/') . ')\s*=(.*)$/', $line, $m) === 1) {
                return [
                    'key' => $m[1],
                    'value' => trim($m[2]),
                    'commented' => false,
                    'line' => $actualLineNumber,
                    'rawLine' => $line,
                ];
            }
        }
        return null;
    }

    public function exists(string $key): bool
    {
        foreach ($this->entries() as $entry) {
            if ($entry['key'] === $key) {
                return true;
            }
        }

        return false;
    }

    /** Raw value without quotes and without escape processing; null when absent. */
    public function read(string $key): ?string
    {
        foreach ($this->entries() as $entry) {
            if ($entry['key'] === $key && !$entry['commented']) {
                return self::unquote($entry['value']);
            }
        }

        return null;
    }

    /** Sets or replaces one key. Preserves everything else in the file. */
    public function write(string $key, string $value): void
    {
        $lines = $this->lines();
        $written = false;
        foreach ($lines as $index => $line) {
            if (preg_match('/^(\s*)(' . preg_quote($key, '/') . ')\s*=.*$/', $line, $m) === 1
                && !preg_match('/^\s*#/', $line)) {
                $lines[$index] = $key . '=' . self::quote($value);
                $written = true;
                break;
            }
        }
        if (!$written) {
            $lines[] = $key . '=' . self::quote($value);
        }

        $this->persist($lines);
    }

    /**
     * Removes one key from the file. Preserves comments, blank lines and other keys.
     */
    public function remove(string $key): void
    {
        $lines = $this->lines();
        $removed = false;
        foreach ($lines as $index => $line) {
            if (preg_match('/^(\s*)(' . preg_quote($key, '/') . ')\s*=.*$/', $line, $m) === 1
                && !preg_match('/^\s*#/', $line)) {
                unset($lines[$index]);
                $removed = true;
                break;
            }
        }
        if ($removed) {
            $this->persist(array_values($lines));
        }
    }

    /**
     * Toggle the comment state of a variable (enable/disable).
     * If currently active, comment it out. If currently commented, uncomment it.
     */
    public function toggleComment(string $key): void
    {
        $entry = $this->getEntry($key);
        if ($entry === null) {
            throw new EnvWriteException(sprintf('Key "%s" not found in .env file.', $key));
        }

        $lines = $this->lines();
        $lineIndex = $entry['line'] - 1;
        $currentLine = $lines[$lineIndex];

        if ($entry['commented']) {
            // Uncomment: remove the # prefix
            $newLine = preg_replace('/^\s*#\s*/', '', $currentLine);
        } else {
            // Comment: add # prefix
            $newLine = '# ' . $currentLine;
        }

        $lines[$lineIndex] = $newLine;
        $this->persist($lines);
    }

    public function backupPath(): ?string
    {
        $backups = $this->backups();

        return $backups === [] ? null : $this->dir() . '/' . $backups[0];
    }

    /** @return list<string> most recent backup file names first */
    public function backups(): array
    {
        $names = [];
        foreach (scandir($this->dir()) ?: [] as $name) {
            if (preg_match(self::BACKUP_PATTERN, $name) === 1) {
                $names[] = $name;
            }
        }
        rsort($names);

        return $names;
    }

    public function restoreLatestBackup(): void
    {
        $backup = $this->backupPath();
        if ($backup === null || !is_file($backup)) {
            throw new EnvWriteException('No .env backup exists yet.');
        }
        $this->makeBackup();
        $content = file_get_contents($backup);
        if ($content === false) {
            throw new EnvWriteException('The backup file could not be read.');
        }
        $this->atomicWrite($content);
    }

    /** @return list<string> */
    private function lines(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $content = file_get_contents($this->path);
        if ($content === false) {
            throw new EnvWriteException('The .env file could not be read.');
        }

        return explode("\n", $content);
    }

    /** @param list<string> $lines */
    private function persist(array $lines): void
    {
        $this->makeBackup();
        $this->atomicWrite(implode("\n", $lines));
    }

    private function makeBackup(): void
    {
        if (!is_file($this->path)) {
            return;
        }
        $target = $this->dir() . '/.env.backup-' . date('Y-m-d-His');
        if (!copy($this->path, $target)) {
            throw new EnvWriteException('The pre-write backup could not be created.');
        }
        $this->pruneBackups();
    }

    private function pruneBackups(): void
    {
        $backups = $this->backups();
        if (count($backups) <= self::MAX_BACKUPS) {
            return;
        }
        foreach (array_slice($backups, self::MAX_BACKUPS) as $stale) {
            @unlink($this->dir() . '/' . $stale);
        }
    }

    private function atomicWrite(string $content): void
    {
        $tmp = $this->path . '.tmp-' . getmypid();
        if (file_put_contents($tmp, $content) === false) {
            throw new EnvWriteException('The .env file could not be written.');
        }
        if (!rename($tmp, $this->path)) {
            @unlink($tmp);
            throw new EnvWriteException('The .env file could not be replaced atomically.');
        }
    }

    private function dir(): string
    {
        return dirname($this->path);
    }

    private static function quote(string $value): string
    {
        // Boolean values should not be quoted
        if (in_array(strtolower($value), ['true', 'false'], true)) {
            return strtolower($value);
        }
        // Numeric values should not be quoted
        if (preg_match('/^[0-9]+$/', $value) === 1) {
            return $value;
        }
        // Already quoted
        if (preg_match('/^"(.*)"$/', $value) === 1) {
            return $value;
        }
        // Quote everything else
        return '"' . $value . '"';
    }

    private static function unquote(string $value): string
    {
        if (preg_match('/^"(.*)"$/', $value, $m) === 1) {
            return $m[1];
        }
        if (preg_match("/^'(.*)'$/", $value, $m) === 1) {
            return $m[1];
        }

        return $value;
    }
}
