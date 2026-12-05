<?php

declare(strict_types=1);

namespace Zara\Studio\Database;

use Psr\Log\LoggerInterface;
use RuntimeException;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Database\DatabaseConfig;
use Zara\Database\DatabaseInterface;
use Zara\Database\MysqlDatabase;
use Zara\Database\PostgresDatabase;
use Zara\Database\SqliteConfig;
use Zara\Database\SqliteDatabase;
use Zara\Studio\Browsing\DataBrowser;
use Zara\Studio\Browsing\DataBrowserInterface;
use Zara\Studio\Browsing\StudioSqlBuilder;
use Zara\Studio\Editing\RowEditor;
use Zara\Studio\Editing\RowEditorInterface;
use Zara\Studio\Editing\SampleDataGenerator;
use Zara\Studio\Editing\TabularDataImporter;
use Zara\Studio\Quoting\StudioQuoterFactory;
use Zara\Studio\Schema\SchemaInspectorFactory;
use Zara\Studio\Schema\SchemaInspectorInterface;

final class StudioConnectionManager
{
    private const SESSION_KEY = 'studio.database_connection';
    private const VERIFIED_AT_KEY = 'studio.database_connection.verified_at';
    private const CONSOLE_TRANSACTION_KEY = 'studio.console.transaction_open';
    private const CONSOLE_TRANSACTION_LOST_KEY = 'studio.console.transaction_lost';

    private ?DatabaseInterface $database = null;
    private ?string $connectionKey = null;
    private ?SchemaInspectorInterface $inspector = null;

    public function __construct(
        private readonly SessionInterface $session,
        private readonly LoggerInterface $logger,
        private readonly string $projectRoot,
    ) {
    }

    /**
     * @param array<string, string> $profile
     */
    public function connect(array $profile): void
    {
        $this->abandonConsoleTransaction($this->database);
        $this->markConsoleTransactionClosed();
        $database = $this->createDatabase($profile);
        $database->connect();
        $database->fetchColumn('SELECT 1');

        $this->session->set(self::SESSION_KEY, $profile);
        $this->session->set(self::VERIFIED_AT_KEY, time());
        $this->session->remove('studio.schema.preview_fingerprint');
        $this->database = $database;
        $this->connectionKey = $this->key($profile);
        $this->inspector = null;
        $this->reconcileConsoleTransaction($this->database);
    }

    public function disconnect(): void
    {
        $this->abandonConsoleTransaction($this->database);
        $this->markConsoleTransactionClosed();
        $this->database?->disconnect();
        $this->database = null;
        $this->connectionKey = null;
        $this->inspector = null;
        $this->session->remove(self::SESSION_KEY);
        $this->session->remove(self::VERIFIED_AT_KEY);
        $this->session->remove('studio.schema.preview_fingerprint');
    }

    public function hasProfile(): bool
    {
        return $this->profile() !== null;
    }

    /** @return array<string, string>|null */
    public function profile(): ?array
    {
        $profile = $this->session->get(self::SESSION_KEY);
        if ($profile === null) {
            return null;
        }
        if (!is_array($profile)) {
            throw new RuntimeException('The saved Studio connection is invalid. Disconnect and configure it again.');
        }
        foreach ($profile as $value) {
            if (!is_string($value)) {
                throw new RuntimeException('The saved Studio connection is invalid. Disconnect and configure it again.');
            }
        }

        return $profile;
    }

    /** @return array<string, string>|null */
    public function displayProfile(): ?array
    {
        $profile = $this->profile();
        if ($profile === null) {
            return null;
        }

        $profile = array_replace([
            'driver' => 'mysql',
            'host' => '',
            'port' => '',
            'database' => '',
            'username' => '',
            'ssl_ca' => '',
        ], $profile);
        unset($profile['password']);

        return $profile;
    }

    public function database(): DatabaseInterface
    {
        return $this->activeDatabase();
    }

    /** Rechecks the active session profile and stores the last successful check time. */
    public function verifyActive(): int
    {
        $this->database()->fetchColumn('SELECT 1');
        $verifiedAt = time();
        $this->session->set(self::VERIFIED_AT_KEY, $verifiedAt);

        return $verifiedAt;
    }

    public function lastVerifiedAt(): ?int
    {
        $value = $this->session->get(self::VERIFIED_AT_KEY);

        return is_int($value) && $value > 0 ? $value : null;
    }

    public function sqliteFileSizeBytes(): ?int
    {
        $profile = $this->profile();
        if (($profile['driver'] ?? '') !== 'sqlite') {
            return null;
        }
        $path = trim($profile['database'] ?? '');
        if ($path === '') {
            return null;
        }
        if (!str_starts_with($path, DIRECTORY_SEPARATOR)) {
            $path = rtrim($this->projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
        }
        $realPath = realpath($path);
        if ($realPath === false || !is_file($realPath)) {
            return null;
        }
        $size = filesize($realPath);

        return $size === false ? null : $size;
    }

    public function inspector(): SchemaInspectorInterface
    {
        $database = $this->activeDatabase();
        $key = $this->key($this->profile() ?? []);
        if ($this->inspector === null || $this->connectionKey !== $key) {
            $this->inspector = SchemaInspectorFactory::forDatabase($database);
        }

        return $this->inspector;
    }

    public function browser(): DataBrowserInterface
    {
        $database = $this->activeDatabase();
        $inspector = $this->inspector();
        $builder = new StudioSqlBuilder(StudioQuoterFactory::forDatabase($database));

        return new DataBrowser($database, $inspector, $builder);
    }

    public function editor(): RowEditorInterface
    {
        $database = $this->activeDatabase();
        $inspector = $this->inspector();
        $builder = new StudioSqlBuilder(StudioQuoterFactory::forDatabase($database));

        return new RowEditor($database, $inspector, $builder);
    }

    public function sampleDataGenerator(): SampleDataGenerator
    {
        return new SampleDataGenerator($this->activeDatabase(), $this->inspector(), $this->editor());
    }

    public function tabularDataImporter(): TabularDataImporter
    {
        return new TabularDataImporter($this->activeDatabase(), $this->inspector(), $this->editor());
    }

    /**
     * @param array<string, string> $profile
     */
    public function reusesPassword(array $profile): bool
    {
        $current = $this->profile();
        if ($current === null || ($current['password'] ?? '') === '') {
            return false;
        }

        foreach (['driver', 'host', 'port', 'database', 'username', 'ssl_ca'] as $key) {
            if (($profile[$key] ?? '') !== ($current[$key] ?? '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, string> $profile
     */
    private function createDatabase(array $profile): DatabaseInterface
    {
        $driver = $profile['driver'] ?? '';
        if ($driver === 'sqlite') {
            $path = trim($profile['database'] ?? '');
            if ($path === '' || $path === ':memory:') {
                throw new \InvalidArgumentException('Choose a file-backed SQLite database; in-memory databases do not persist between Studio requests.');
            }

            return new SqliteDatabase(
                new SqliteConfig(
                    $path,
                    rootDirectory: $this->projectRoot,
                    // The Studio dev server (php -S) is a single process that
                    // tears down all PHP state between requests. A persistent
                    // PDO is the only way the physical connection — and an open
                    // console transaction with it — survives from one request
                    // to the next. Abandoned transactions are rolled back by
                    // reconcileConsoleTransaction().
                    options: [\PDO::ATTR_PERSISTENT => true],
                ),
                $this->logger,
                false,
            );
        }

        $portText = $profile['port'] ?? '';
        if (preg_match('/^[0-9]{1,5}$/D', $portText) !== 1) {
            throw new \InvalidArgumentException('The port must be an integer from 1 to 65535.');
        }
        $port = (int) $portText;
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('The port must be an integer from 1 to 65535.');
        }

        $host = trim($profile['host'] ?? '');
        $username = trim($profile['username'] ?? '');
        $databaseName = trim($profile['database'] ?? '');
        if ($host === '' || $username === '' || $databaseName === '') {
            throw new \InvalidArgumentException('Host, database name, and username are required.');
        }
        if (!in_array($driver, ['mysql', 'postgres'], true)) {
            throw new \InvalidArgumentException('Choose MySQL, PostgreSQL, or SQLite.');
        }

        $sslCa = trim($profile['ssl_ca'] ?? '');
        $options = [];
        if ($driver === 'mysql' && $sslCa !== '') {
            if (!defined('PDO::MYSQL_ATTR_SSL_CA')) {
                throw new \InvalidArgumentException('The pdo_mysql extension is required to configure a MySQL CA certificate.');
            }
            $options[constant('PDO::MYSQL_ATTR_SSL_CA')] = $sslCa;
        }
        // Persistent connection: see the SQLite branch above for why the
        // Studio session connection must survive between requests.
        $options[\PDO::ATTR_PERSISTENT] = true;

        $config = new DatabaseConfig(
            host: $host,
            dbname: $databaseName,
            username: $username,
            password: $profile['password'] ?? '',
            port: $port,
            charset: $driver === 'mysql' ? 'utf8mb4' : 'UTF8',
            options: $options,
            sslCaPath: $sslCa === '' ? null : $sslCa,
        );

        return $driver === 'mysql'
            ? new MysqlDatabase($config, $this->logger, false)
            : new PostgresDatabase($config, $this->logger, false);
    }

    private function activeDatabase(): DatabaseInterface
    {
        $profile = $this->profile();
        if ($profile === null) {
            throw new RuntimeException('Connect a database in Studio before using the table browser.');
        }

        $key = $this->key($profile);
        if ($this->database === null || $this->connectionKey !== $key || !$this->database->isConnected()) {
            if ($this->database !== null && $this->database->isConnected()) {
                // A live connection is being replaced (profile change): a
                // transaction it held cannot continue on the new connection.
                $this->abandonConsoleTransaction($this->database);
                $this->markConsoleTransactionClosed();
            } elseif ($this->database !== null) {
                // The connection was dropped: any transaction it held is gone
                // server-side, so the session flag can only be stale.
                $this->markConsoleTransactionClosed();
            }
            // $this->database === null: a fresh instance in a new request. The
            // persistent connection may carry the transaction begun in the
            // previous request — leave the session flag alone and let
            // reconcileConsoleTransaction() decide below.
            $this->database?->disconnect();
            $this->database = $this->createDatabase($profile);
            $this->database->connect();
            $this->connectionKey = $key;
            $this->inspector = null;
        }
        $this->reconcileConsoleTransaction($this->database);

        return $this->database;
    }

    /**
     * Marks the console transaction as expected for the current session. The
     * flag lets a later request tell an open transaction carried over by the
     * persistent connection (a transaction begun in an earlier request that
     * the user still intends to commit or roll back) apart from one abandoned
     * by a lost session — see reconcileConsoleTransaction().
     */
    public function markConsoleTransactionOpen(): void
    {
        $this->session->set(self::CONSOLE_TRANSACTION_KEY, true);
    }

    public function markConsoleTransactionClosed(): void
    {
        $this->session->remove(self::CONSOLE_TRANSACTION_KEY);
    }

    /**
     * Reconciles the transaction state of a connection with the session flag.
     *
     * A persistent connection survives between requests (the Studio dev server
     * is a single php -S process), so it can reach a new request still holding
     * the transaction begun in a previous one. Three cases:
     *
     * - the session tracks the transaction: keep it — begin/commit/rollback
     *   continue to work across requests through the same physical connection;
     * - no session flag but the connection holds a transaction: it is
     *   abandoned (the session was lost, or ended without closing it) — roll
     *   it back so locks are never left dangling on the pooled connection;
     * - the session flag exists but no transaction is open: it ended outside
     *   the console (implicit commit, dropped connection) — drop the flag.
     */
    private function reconcileConsoleTransaction(?DatabaseInterface $database): void
    {
        if ($database === null || !$database->isConnected()) {
            return;
        }

        if ($database->isInTransaction()) {
            if ($this->session->get(self::CONSOLE_TRANSACTION_KEY) === true) {
                return;
            }
            try {
                $database->rollback();
                $this->logger->warning('Rolled back an abandoned Studio console transaction left open on the reused connection.');
            } catch (\Throwable $e) {
                $this->logger->error('Failed to roll back an abandoned Studio console transaction: ' . $e->getMessage());
            }
            $this->session->set(self::CONSOLE_TRANSACTION_LOST_KEY, true);
            $this->markConsoleTransactionClosed();

            return;
        }

        if ($this->session->get(self::CONSOLE_TRANSACTION_KEY) === true) {
            // The tracked transaction no longer exists: it was rolled back
            // when its request ended (PHP destroys the request's PDO objects,
            // rolling back open transactions), so the session flag can only
            // be stale. Warn the user instead of dropping it silently.
            $this->markConsoleTransactionClosed();
            $this->session->set(self::CONSOLE_TRANSACTION_LOST_KEY, true);
        }
    }

    /**
     * Whether a tracked console transaction was lost since the last check —
     * rolled back when its request ended, or abandoned on a reused
     * connection. The notice is consumed on first read so the console
     * surfaces it exactly once.
     */
    public function pullConsoleTransactionLost(): bool
    {
        if ($this->session->get(self::CONSOLE_TRANSACTION_LOST_KEY) !== true) {
            return false;
        }
        $this->session->remove(self::CONSOLE_TRANSACTION_LOST_KEY);

        return true;
    }

    /**
     * Unconditionally closes a transaction held by a connection that is about
     * to be discarded or shut down (profile change, disconnect, logout): the
     * transaction cannot be continued on the next connection, and leaving it
     * open would strand locks on the pooled persistent connection.
     */
    private function abandonConsoleTransaction(?DatabaseInterface $database): void
    {
        if ($database === null || !$database->isConnected() || !$database->isInTransaction()) {
            return;
        }

        try {
            $database->rollback();
            $this->logger->warning('Rolled back the Studio console transaction before closing the connection.');
        } catch (\Throwable $e) {
            $this->logger->error('Failed to roll back the Studio console transaction before closing the connection: ' . $e->getMessage());
        }
    }

    /** @param array<string, string> $profile */
    private function key(array $profile): string
    {
        return hash('sha256', $this->session->getId() . "\0" . serialize($profile));
    }
}
