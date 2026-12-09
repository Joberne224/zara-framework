<?php

declare(strict_types=1);

namespace Zara\Studio\Database;

use InvalidArgumentException;
use PDO;
use PDOException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Zara\Core\Config\Env;
use Zara\Database\SqliteConfig;
use Zara\Database\SqliteDatabase;

/**
 * Provisions SQLite databases as files inside the project's storage/ directory.
 *
 * SQLite has no server and no admin account: a "database" is a file, so
 * creating one means creating storage/<name>.sqlite and dropping one means
 * deleting that file (with its WAL/SHM/journal siblings). The framework's
 * SqliteConfig confines every path beneath the project root, so a Studio
 * request can never point the provisioner outside storage/.
 *
 * Like the MySQL/PostgreSQL provisioners, this intentionally does not reuse
 * the application's DatabaseInterface service, and it is available only in a
 * development environment.
 */
final class SqliteStudioDatabaseProvisioner implements StudioDatabaseProvisionerInterface
{
    private const DATABASE_DIRECTORY = 'storage';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly string $projectRoot,
    ) {
    }

    public function configurationError(): ?string
    {
        try {
            $this->assertDevelopment();
            $directory = $this->directory();
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                return sprintf(
                    'Studio cannot create its SQLite database directory (%s). Check the project storage permissions.',
                    self::DATABASE_DIRECTORY
                );
            }
            if (!is_writable($directory)) {
                return sprintf(
                    'Studio cannot write to its SQLite database directory (%s). Check the project storage permissions.',
                    self::DATABASE_DIRECTORY
                );
            }

            return null;
        } catch (RuntimeException | InvalidArgumentException $exception) {
            return $exception->getMessage();
        }
    }

    public function createDatabase(string $name, ?string $collation = null): void
    {
        unset($collation);
        $this->assertDevelopment();
        $label = $this->assertDatabaseLabel($name);
        $relativePath = self::DATABASE_DIRECTORY . '/' . $label . '.sqlite';
        if (is_file($this->directory() . DIRECTORY_SEPARATOR . $label . '.sqlite')) {
            throw new InvalidArgumentException(sprintf('A SQLite database file "%s" already exists.', $relativePath));
        }

        // Connecting creates the file; a disconnect leaves an empty database on disk.
        $database = new SqliteDatabase(
            new SqliteConfig($relativePath, rootDirectory: $this->projectRoot),
            $this->logger,
            false,
        );
        $database->connect();
        $database->disconnect();
    }

    public function dropDatabase(string $name, string $confirmation): void
    {
        $this->assertDevelopment();
        $path = $this->resolveDatabasePath($name);
        if ($confirmation !== $name) {
            throw new InvalidArgumentException('The confirmation must exactly match the database name.');
        }
        if ($this->isApplicationDatabase($path)) {
            throw new InvalidArgumentException('The application database is protected and cannot be deleted from Studio.');
        }

        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($path . $suffix) && !@unlink($path . $suffix) && is_file($path . $suffix)) {
                throw new InvalidArgumentException(sprintf('Studio could not delete the file "%s". Check the project storage permissions.', $this->relativeName($path)));
            }
        }
    }

    public function inventory(): array
    {
        $databases = [];
        $totalSizeBytes = 0;
        $totalTables = 0;
        $pattern = '#^[A-Za-z0-9][A-Za-z0-9._-]*\.(?:sqlite|sqlite3|db)$#i';
        $files = is_dir($this->directory()) ? scandir($this->directory()) : false;
        foreach ($files === false ? [] : $files as $file) {
            if (!is_string($file) || preg_match($pattern, $file) !== 1 || !is_file($this->directory() . DIRECTORY_SEPARATOR . $file)) {
                continue;
            }
            $name = self::DATABASE_DIRECTORY . '/' . $file;
            $size = (int) filesize($this->directory() . DIRECTORY_SEPARATOR . $file);
            $totalSizeBytes += $size;
            $tableCount = $this->tableCount($this->directory() . DIRECTORY_SEPARATOR . $file);
            $totalTables += $tableCount ?? 0;
            $databases[] = [
                'database_name' => $name,
                'table_count' => $tableCount,
                'size_bytes' => $size,
                'size_label' => $this->formatBytes($size),
            ];
        }
        usort($databases, static fn (array $left, array $right): int => strcasecmp($left['database_name'], $right['database_name']));

        return [
            'databases' => $databases,
            'databaseCount' => count($databases),
            'tableCount' => count($databases) === 0 ? null : $totalTables,
            'totalSizeBytes' => $totalSizeBytes,
            'storageLabel' => $this->formatBytes($totalSizeBytes),
        ];
    }

    public function databaseOverview(string $name): array
    {
        $path = $this->resolveDatabasePath($name);
        $connection = $this->openReadOnly($path);
        $sizeBytes = (int) filesize($path);

        try {
            $encoding = (string) $connection->query('PRAGMA encoding')->fetchColumn();
            $tables = $connection->query(
                "SELECT name AS table_name, type AS table_type, '' AS engine, '—' AS row_estimate, 0 AS size_bytes
                 FROM sqlite_master
                 WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%'
                 ORDER BY name"
            )->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $connection = null;
        }

        return [
            'schema' => ['charset_name' => $encoding],
            'tables' => $tables,
            'databaseCount' => 1,
            'tableCount' => count($tables),
            'storageLabel' => $this->formatBytes($sizeBytes),
        ];
    }

    /** Inventory names are storage-relative paths; the controller reuses this to mark rows manageable. */
    public function isValidDatabaseName(string $name): bool
    {
        try {
            $this->resolveDatabasePath($name);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function openReadOnly(string $path): PDO
    {
        try {
            // Read-only: inspection must never create or migrate a file as a side effect.
            // Prefer the driver-specific Pdo\Sqlite constants — the global
            // PDO::SQLITE_* aliases are deprecated (PHP 8.1) and removed in PHP 9.
            // The lookup stays dynamic (defined()/constant()) because some PHP
            // builds do not expose the Pdo\Sqlite class at all, and the same
            // guarded-constant pattern is used for the MySQL driver constants.
            $openFlagOption = defined('Pdo\Sqlite::ATTR_OPEN_FLAGS')
                ? constant('Pdo\Sqlite::ATTR_OPEN_FLAGS')
                : constant('PDO::SQLITE_ATTR_OPEN_FLAGS');
            $readOnlyFlag = defined('Pdo\Sqlite::OPEN_READONLY')
                ? constant('Pdo\Sqlite::OPEN_READONLY')
                : constant('PDO::SQLITE_OPEN_READONLY');
            $connection = new PDO('sqlite:' . $path, null, null, [$openFlagOption => $readOnlyFlag]);
            $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (PDOException $exception) {
            throw new InvalidArgumentException('The SQLite database file is not readable.', previous: $exception);
        }

        return $connection;
    }

    private function tableCount(string $path): ?int
    {
        try {
            $connection = $this->openReadOnly($path);
        } catch (InvalidArgumentException) {
            return null;
        }

        try {
            $count = $connection->query(
                "SELECT COUNT(*) FROM sqlite_master WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%'"
            )->fetchColumn();

            return (int) $count;
        } catch (PDOException) {
            return null;
        } finally {
            $connection = null;
        }
    }

    /**
     * Creation takes a bare label (the same shape as MySQL's names) and turns it
     * into storage/<label>.sqlite. Inventory and drop use the full relative path.
     */
    private function assertDatabaseLabel(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $name) !== 1) {
            throw new InvalidArgumentException('Database names must use 1–64 letters, numbers, or underscores and start with a letter or underscore.');
        }

        return $name;
    }

    /**
     * Accepts "storage/test.sqlite" (inventory form) or "test.sqlite", resolves
     * it inside the project's storage directory, and rejects anything else.
     *
     * @return non-empty-string absolute, real path
     */
    private function resolveDatabasePath(string $name): string
    {
        $name = str_replace('\\', '/', trim($name));
        $name = str_starts_with(strtolower($name), self::DATABASE_DIRECTORY . '/')
            ? substr($name, strlen(self::DATABASE_DIRECTORY) + 1)
            : $name;
        if (preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]*\.(?:sqlite|sqlite3|db)$#iD', $name) !== 1) {
            throw new InvalidArgumentException('SQLite database names must be a file name with a .sqlite, .sqlite3, or .db extension.');
        }

        $root = realpath($this->projectRoot);
        $directory = $this->directory();
        if ($root === false) {
            throw new InvalidArgumentException('The project root directory is unavailable.');
        }
        $path = $directory . DIRECTORY_SEPARATOR . basename($name);
        $realPath = realpath($path);
        if ($realPath === false
            || !str_starts_with($realPath, $directory . DIRECTORY_SEPARATOR)
            || !is_file($realPath)) {
            throw new InvalidArgumentException(sprintf('The SQLite database "%s" was not found.', self::DATABASE_DIRECTORY . '/' . basename($name)));
        }

        return $realPath;
    }

    private function directory(): string
    {
        return rtrim($this->projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::DATABASE_DIRECTORY;
    }

    private function relativeName(string $absolutePath): string
    {
        $prefix = rtrim($this->projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_replace(DIRECTORY_SEPARATOR, '/', str_starts_with($absolutePath, $prefix) ? substr($absolutePath, strlen($prefix)) : $absolutePath);
    }

    /**
     * The framework cannot know which file the application's own services.yaml
     * points at, but when DB_DRIVER is sqlite the conventional file name is the
     * DB_NAME value, so refuse to delete that one.
     */
    private function isApplicationDatabase(string $path): bool
    {
        $applicationName = Env::raw('DB_NAME');
        if (strtolower(trim((string) Env::raw('DB_DRIVER'))) !== 'sqlite' || $applicationName === null) {
            return false;
        }

        return strcasecmp(pathinfo($path, PATHINFO_FILENAME), $applicationName) === 0;
    }

    private function assertDevelopment(): void
    {
        if (!Env::isDevelopment()) {
            throw new InvalidArgumentException('Studio database provisioning is available only in development.');
        }
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) max(0, $bytes);
        $unit = 0;
        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return number_format($size, $unit === 0 ? 0 : 1) . ' ' . $units[$unit];
    }
}
