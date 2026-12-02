<?php
declare(strict_types=1);

namespace Zara\Studio\Database;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Zara\Core\Config\Env;
use Zara\Database\Admin\DatabaseAdminService;
use Zara\Database\DatabaseConfig;
use Zara\Database\MysqlDatabase;

/**
 * Provisions MySQL databases with a dedicated, server-level connection.
 * It intentionally does not reuse the application's DatabaseInterface service.
 */
final class MysqlStudioDatabaseProvisioner implements StudioDatabaseProvisionerInterface
{
    private ?DatabaseAdminService $admin = null;

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function configurationError(): ?string
    {
        try {
            $this->databaseConfig();
            return null;
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }
    }

    public function createDatabase(string $name, ?string $collation = null): void
    {
        $this->adminService()->createDatabase($name, $collation);
    }

    /** @return list<array{name: string, charset: string, default: bool}> */
    public function collations(): array
    {
        return $this->adminService()->collations();
    }

    public function dropDatabase(string $name, string $confirmation): void
    {
        // The Studio connection has no default database, so the service cannot
        // know which schema the application uses: guard it here.
        if ($name !== '' && strcasecmp($name, Env::raw('DB_NAME') ?? '') === 0) {
            throw new InvalidArgumentException('The application database is protected and cannot be deleted from Studio.');
        }

        $this->adminService()->dropDatabase($name, $confirmation);
    }

    public function inventory(): array
    {
        return $this->adminService()->databaseInventory();
    }

    public function databaseOverview(string $name): array
    {
        return $this->adminService()->overview($name);
    }

    private function adminService(): DatabaseAdminService
    {
        if ($this->admin === null) {
            $database = new MysqlDatabase($this->databaseConfig(), $this->logger);
            $this->admin = new DatabaseAdminService($database);
        }

        return $this->admin;
    }

    private function databaseConfig(): DatabaseConfig
    {
        if (!Env::isDevelopment()) {
            throw new RuntimeException('Studio database provisioning is available only in development.');
        }

        $required = [
            'STUDIO_MYSQL_ADMIN_HOST' => Env::raw('STUDIO_MYSQL_ADMIN_HOST'),
            'STUDIO_MYSQL_ADMIN_PORT' => Env::raw('STUDIO_MYSQL_ADMIN_PORT'),
            'STUDIO_MYSQL_ADMIN_USER' => Env::raw('STUDIO_MYSQL_ADMIN_USER'),
            'STUDIO_MYSQL_ADMIN_PASS' => Env::raw('STUDIO_MYSQL_ADMIN_PASS'),
        ];
        $missing = array_keys(array_filter($required, static fn (?string $value): bool => $value === null));
        if ($missing !== []) {
            throw new InvalidArgumentException(
                'Configure the dedicated server connection variables in your local environment: '
                . implode(', ', $missing) . '.'
            );
        }

        $portValue = $required['STUDIO_MYSQL_ADMIN_PORT'];
        if ($portValue === null || preg_match('/^[0-9]{1,5}$/D', $portValue) !== 1) {
            throw new InvalidArgumentException('STUDIO_MYSQL_ADMIN_PORT must be an integer from 1 to 65535.');
        }
        $port = (int) $portValue;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('STUDIO_MYSQL_ADMIN_PORT must be an integer from 1 to 65535.');
        }

        $host = (string) $required['STUDIO_MYSQL_ADMIN_HOST'];
        $sslCaPath = Env::raw('STUDIO_MYSQL_ADMIN_SSL_CA');
        if (!in_array(strtolower(trim($host)), ['localhost', '127.0.0.1', '::1'], true) && $sslCaPath === null) {
            throw new InvalidArgumentException(
                'Remote MySQL connections require STUDIO_MYSQL_ADMIN_SSL_CA with the trusted server CA certificate path.'
            );
        }
        $options = [];
        if ($sslCaPath !== null) {
            if (!defined('PDO::MYSQL_ATTR_SSL_CA')) {
                throw new InvalidArgumentException('The pdo_mysql extension is required for a configured MySQL CA certificate.');
            }
            $options[constant('PDO::MYSQL_ATTR_SSL_CA')] = $sslCaPath;
        }

        return new DatabaseConfig(
            host: $host,
            dbname: '',
            username: (string) $required['STUDIO_MYSQL_ADMIN_USER'],
            password: (string) $required['STUDIO_MYSQL_ADMIN_PASS'],
            port: $port,
            charset: 'utf8mb4',
            options: $options,
            sslCaPath: $sslCaPath,
            allowEmptyDbname: true,
        );
    }
}
