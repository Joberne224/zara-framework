<?php

declare(strict_types=1);

namespace Zara\Studio\Database;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Zara\Core\Config\Env;
use Zara\Database\DatabaseConfig;
use Zara\Database\PostgresDatabase;

/** Provisions PostgreSQL databases through a dedicated server-level connection. */
final class PostgresStudioDatabaseProvisioner implements StudioDatabaseProvisionerInterface
{
    private ?PostgresDatabase $server = null;

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function configurationError(): ?string
    {
        try {
            $this->databaseConfig('postgres');

            return null;
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }
    }

    public function inventory(): array
    {
        $rows = $this->server()->query(
            "SELECT datname AS database_name, pg_database_size(datname)::bigint AS size_bytes
             FROM pg_database
             WHERE NOT datistemplate AND datallowconn AND datname <> 'postgres'
             ORDER BY datname"
        );
        $databases = [];
        $totalSizeBytes = 0;
        foreach ($rows as $row) {
            $size = (int) ($row['size_bytes'] ?? 0);
            $totalSizeBytes += $size;
            $databases[] = [
                'database_name' => (string) $row['database_name'],
                'table_count' => null,
                'size_bytes' => $size,
                'size_label' => $this->formatBytes($size),
            ];
        }

        return [
            'databases' => $databases,
            'databaseCount' => count($databases),
            'tableCount' => null,
            'totalSizeBytes' => $totalSizeBytes,
            'storageLabel' => $this->formatBytes($totalSizeBytes),
        ];
    }

    public function databaseOverview(string $name): array
    {
        $this->assertDatabaseName($name);
        $database = new PostgresDatabase($this->databaseConfig($name), $this->logger);
        $database->connect();

        try {
            $schema = $database->fetchOne(
                'SELECT pg_encoding_to_char(encoding) AS charset_name, datcollate AS collation_name
                 FROM pg_database WHERE datname = current_database()'
            ) ?? [];
            $sizeBytes = (int) $database->fetchColumn('SELECT pg_database_size(current_database())');
            $tables = $database->query(
                "SELECT table_name, table_type, '' AS engine, '—' AS row_estimate,
                        CASE WHEN table_type = 'BASE TABLE'
                             THEN pg_total_relation_size(format('%I.%I', table_schema, table_name))
                             ELSE 0 END AS size_bytes
                 FROM information_schema.tables
                 WHERE table_schema = current_schema()
                 ORDER BY table_name"
            );

            return [
                'schema' => $schema,
                'tables' => $tables,
                'databaseCount' => 1,
                'tableCount' => count($tables),
                'storageLabel' => $this->formatBytes($sizeBytes),
            ];
        } finally {
            $database->disconnect();
        }
    }

    public function createDatabase(string $name, ?string $collation = null): void
    {
        unset($collation);
        $this->assertDatabaseName($name);
        if ($this->databaseExists($name)) {
            throw new InvalidArgumentException('A database with this name already exists.');
        }
        $this->server()->execute('CREATE DATABASE ' . $this->server()->quoteIdentifier($name));
    }

    public function dropDatabase(string $name, string $confirmation): void
    {
        $this->assertDatabaseName($name);
        if ($confirmation !== $name) {
            throw new InvalidArgumentException('The confirmation must exactly match the database name.');
        }
        if (in_array(strtolower($name), ['postgres', 'template0', 'template1'], true)) {
            throw new InvalidArgumentException('PostgreSQL system databases are protected.');
        }
        if (strcasecmp($name, Env::raw('DB_NAME') ?? '') === 0) {
            throw new InvalidArgumentException('The application database is protected and cannot be deleted from Studio.');
        }
        if (!$this->databaseExists($name)) {
            throw new InvalidArgumentException('Database is unavailable or not permitted for the current PostgreSQL account.');
        }

        $this->server()->execute('DROP DATABASE ' . $this->server()->quoteIdentifier($name));
    }

    private function server(): PostgresDatabase
    {
        if ($this->server === null || !$this->server->isConnected()) {
            $this->server?->disconnect();
            $this->server = new PostgresDatabase($this->databaseConfig('postgres'), $this->logger);
            $this->server->connect();
        }

        return $this->server;
    }

    private function databaseExists(string $name): bool
    {
        return $this->server()->fetchColumn(
            'SELECT COUNT(*) FROM pg_database WHERE datname = ?',
            [$name]
        ) > 0;
    }

    private function databaseConfig(string $database): DatabaseConfig
    {
        if (!Env::isDevelopment()) {
            throw new RuntimeException('Studio database provisioning is available only in development.');
        }

        $required = [
            'STUDIO_PG_ADMIN_HOST' => Env::raw('STUDIO_PG_ADMIN_HOST'),
            'STUDIO_PG_ADMIN_PORT' => Env::raw('STUDIO_PG_ADMIN_PORT'),
            'STUDIO_PG_ADMIN_USER' => Env::raw('STUDIO_PG_ADMIN_USER'),
            'STUDIO_PG_ADMIN_PASS' => Env::raw('STUDIO_PG_ADMIN_PASS'),
        ];
        $missing = array_keys(array_filter($required, static fn (?string $value): bool => $value === null));
        if ($missing !== []) {
            throw new InvalidArgumentException(
                'Configure the dedicated PostgreSQL server connection variables in your local environment: '
                . implode(', ', $missing) . '.'
            );
        }

        $portValue = $required['STUDIO_PG_ADMIN_PORT'];
        if ($portValue === null || preg_match('/^[0-9]{1,5}$/D', $portValue) !== 1) {
            throw new InvalidArgumentException('STUDIO_PG_ADMIN_PORT must be an integer from 1 to 65535.');
        }
        $port = (int) $portValue;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('STUDIO_PG_ADMIN_PORT must be an integer from 1 to 65535.');
        }

        $host = (string) $required['STUDIO_PG_ADMIN_HOST'];
        $sslCaPath = Env::raw('STUDIO_PG_ADMIN_SSL_CA');
        if (!in_array(strtolower(trim($host)), ['localhost', '127.0.0.1', '::1'], true)
            && !str_starts_with($host, '/')
            && $sslCaPath === null) {
            throw new InvalidArgumentException(
                'Remote PostgreSQL connections require STUDIO_PG_ADMIN_SSL_CA with the trusted server CA certificate path.'
            );
        }

        return new DatabaseConfig(
            host: $host,
            dbname: $database,
            username: (string) $required['STUDIO_PG_ADMIN_USER'],
            password: (string) $required['STUDIO_PG_ADMIN_PASS'],
            port: $port,
            charset: 'UTF8',
            sslCaPath: $sslCaPath,
        );
    }

    private function assertDatabaseName(string $name): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D', $name) !== 1) {
            throw new InvalidArgumentException('Database names must use 1–63 letters, numbers, or underscores and start with a letter or underscore.');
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
