<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Database\DatabaseInterface;
use Zara\Studio\Database\StudioConnectionManager;

/**
 * Manages database console instances for different database engines.
 * Provides the appropriate console based on the current connection.
 */
final class DatabaseConsoleManager
{
    private ?DatabaseConsoleInterface $console = null;
    private ?string $connectionKey = null;

    public function __construct(
        private readonly StudioConnectionManager $connectionManager,
        private readonly SessionInterface $session,
    ) {
    }

    /**
     * Get the appropriate console for the current connection.
     *
     * @throws \RuntimeException If no database is connected
     */
    public function getConsole(): DatabaseConsoleInterface
    {
        $profile = $this->connectionManager->profile();

        if ($profile === null) {
            throw new \RuntimeException('No database connected. Connect to a database first.');
        }

        $key = $this->getConnectionKey($profile);

        // Return cached console if connection hasn't changed
        if ($this->console !== null && $this->connectionKey === $key) {
            return $this->console;
        }

        $database = $this->connectionManager->database();
        $driver = $profile['driver'] ?? '';
        $databaseName = $profile['database'] ?? '';

        $this->console = $this->createConsole($database, $driver, $databaseName, $this->session);
        $this->connectionKey = $key;

        return $this->console;
    }

    /**
     * Create a console instance based on the database driver.
     */
    private function createConsole(
        DatabaseInterface $database,
        string $driver,
        string $databaseName,
        SessionInterface $session,
    ): DatabaseConsoleInterface {
        switch (strtolower($driver)) {
            case 'mysql':
                return new MySQLConsole($database, $session, $databaseName);

            case 'postgres':
                return new PostgreSQLConsole($database, $session, $databaseName);

            case 'sqlite':
                return new SQLiteConsole($database, $session, $databaseName);

            default:
                throw new \InvalidArgumentException(sprintf(
                    'Unsupported database driver: %s',
                    $driver
                ));
        }
    }

    /**
     * Get the console for a specific database driver.
     * This allows getting a console without changing the active connection.
     *
     * @param string $driver Database driver (mysql, postgres, sqlite)
     * @param array<string, string> $profile Connection profile
     */
    public function getConsoleForDriver(string $driver, array $profile): DatabaseConsoleInterface
    {
        // This method would need to create a new database connection
        // For now, we'll just use the current connection
        $database = $this->connectionManager->database();
        $databaseName = $profile['database'] ?? '';

        return $this->createConsole($database, $driver, $databaseName, $this->session);
    }

    /**
     * Check if a console is available for the current connection.
     */
    public function hasConsole(): bool
    {
        return $this->connectionManager->hasProfile();
    }

    /**
     * Invalidate the cached console (e.g., after disconnection).
     */
    public function invalidateConsole(): void
    {
        $this->console = null;
        $this->connectionKey = null;
    }

    /**
     * Generate a unique key for the connection.
     *
     * @param array<string, string> $profile Connection profile
     */
    private function getConnectionKey(array $profile): string
    {
        return hash('sha256', serialize($profile));
    }
}
