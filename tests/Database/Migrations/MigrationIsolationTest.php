<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Symfony\Component\Console\Tester\CommandTester;
use Zara\Container\Container;
use Zara\Core\Application as ConsoleApplication;
use Zara\Core\Config\Env;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Core\Routing\Router;
use Zara\Database\DatabaseInterface;
use Zara\Database\Migrations\Internal\MigrationClassResolver;
use Zara\Database\Migrations\Internal\MigrationExecutor;
use Zara\Database\Migrations\Internal\MigrationFileScanner;
use Zara\Database\Migrations\Internal\MigrationRepository;
use Zara\Database\Migrations\MigrationRunner;
use Zara\Database\Schema\Schema;
use Zara\Database\SqliteConfig;
use Zara\Database\SqliteDatabase;
use Zara\Studio\Migrations\AppliedMigrations;
use Zara\Studio\Migrations\MigrationsModule;

function expectMigrationIsolation(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function writeMigrationFixture(string $directory, string $namespace, string $table): string
{
    if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
        throw new RuntimeException(sprintf('Unable to create migration fixture directory "%s".', $directory));
    }

    $migrationName = '2026_12_02_163900_create_migration_probe_table';
    $filePath = $directory . '/' . $migrationName . '.php';
    $tableLiteral = var_export($table, true);
    $contents = <<<PHP
<?php
declare(strict_types=1);

namespace {$namespace};

final class CreateMigrationProbeTable extends \\Zara\\Database\\Migrations\\Migration
{
    public function up(\\Zara\\Database\\DatabaseInterface \$db, \\Zara\\Database\\Schema\\Schema \$schema): void
    {
        \$schema->create({$tableLiteral}, static function (\\Zara\\Database\\Schema\\Blueprint \$table): void {
            \$table->id();
        });
    }

    public function down(\\Zara\\Database\\DatabaseInterface \$db, \\Zara\\Database\\Schema\\Schema \$schema): void
    {
        \$schema->dropIfExists({$tableLiteral});
    }
}
PHP;

    if (file_put_contents($filePath, $contents) === false) {
        throw new RuntimeException(sprintf('Unable to write migration fixture "%s".', $filePath));
    }

    return $migrationName;
}

function sqliteTableExists(SqliteDatabase $database, string $table): bool
{
    return $database->fetchOne(
        'SELECT name FROM sqlite_master WHERE type = ? AND name = ?',
        ['table', $table],
    ) !== null;
}

final class MigrationIsolationModuleProbe
{
    public function __construct(
        public readonly MigrationRunner $runner,
        public readonly AppliedMigrations $status,
    ) {
    }
}

function runConsoleCommand(ConsoleApplication $application, string $name): int
{
    return (new CommandTester($application->find($name)))->execute([]);
}

if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
    echo "Skipping migration isolation integration tests: pdo_sqlite is unavailable.\n";
    exit(0);
}

$temporaryRoot = sys_get_temp_dir() . '/zara-migration-isolation-' . bin2hex(random_bytes(8));
if (!mkdir($temporaryRoot, 0700, true) && !is_dir($temporaryRoot)) {
    throw new RuntimeException('Unable to create migration isolation test directory.');
}

$oldAppNamespace = getenv('APP_NAMESPACE');
$oldEnvAppNamespace = $_ENV['APP_NAMESPACE'] ?? null;
$oldServerAppNamespace = $_SERVER['APP_NAMESPACE'] ?? null;
$fixtureFiles = [];
$directories = [$temporaryRoot];
$database = new SqliteDatabase(new SqliteConfig(':memory:'));

try {
    $database->connect();
    $schema = Schema::forDatabase($database);

    foreach (['zara_migrations; DROP TABLE users', 'zara.cms_migrations', ''] as $invalidTable) {
        try {
            new MigrationRepository($database, $schema, $invalidTable);
            throw new RuntimeException('An invalid migration history table name was accepted.');
        } catch (Zara\Database\Exceptions\InvalidIdentifierException) {
        }
    }

    $hostPath = $temporaryRoot . '/host';
    $cmsPath = $temporaryRoot . '/cms';
    $directories[] = $hostPath;
    $directories[] = $cmsPath;

    $suffix = bin2hex(random_bytes(6));
    $hostNamespace = 'ZaraMigrationHost' . $suffix . '\\Database\\Migrations';
    $cmsNamespace = 'ZaraMigrationCms' . $suffix . '\\Database\\Migrations';
    $hostMigrationName = writeMigrationFixture($hostPath, $hostNamespace, 'migration_probe_host');
    $cmsMigrationName = writeMigrationFixture($cmsPath, $cmsNamespace, 'migration_probe_cms');
    $fixtureFiles[] = $hostPath . '/' . $hostMigrationName . '.php';
    $fixtureFiles[] = $cmsPath . '/' . $cmsMigrationName . '.php';

    $hostRepository = new MigrationRepository($database, $schema);
    $cmsRepository = new MigrationRepository($database, $schema, 'zara_cms_migrations');
    $hostRepository->ensureTableExists();
    $cmsRepository->ensureTableExists();

    expectMigrationIsolation(sqliteTableExists($database, 'zara_migrations'), 'The default history table was not retained.');
    expectMigrationIsolation(sqliteTableExists($database, 'zara_cms_migrations'), 'The custom history table was not created.');

    $hostRunner = new MigrationRunner(
        $database,
        $schema,
        new MigrationFileScanner($hostPath),
        new MigrationClassResolver($hostNamespace, $hostPath),
        $hostRepository,
        new MigrationExecutor(),
    );
    $cmsRunner = new MigrationRunner(
        $database,
        $schema,
        new MigrationFileScanner($cmsPath),
        new MigrationClassResolver($cmsNamespace, $cmsPath),
        $cmsRepository,
        new MigrationExecutor(),
    );

    expectMigrationIsolation($hostRunner->migrate() === [$hostMigrationName], 'The default-history migration did not run.');
    expectMigrationIsolation($cmsRunner->migrate() === [$cmsMigrationName], 'The custom-history migration did not run independently.');
    expectMigrationIsolation($hostRepository->getApplied() === [$hostMigrationName], 'The default history contains another application migration.');
    expectMigrationIsolation($cmsRepository->getApplied() === [$cmsMigrationName], 'The custom history contains another application migration.');
    expectMigrationIsolation(
        sqliteTableExists($database, 'migration_probe_host') && sqliteTableExists($database, 'migration_probe_cms'),
        'Both applications did not create their own tables.',
    );

    expectMigrationIsolation($hostRunner->rollback() === [$hostMigrationName], 'The default runner rolled back an unexpected migration.');
    expectMigrationIsolation(
        !sqliteTableExists($database, 'migration_probe_host') && sqliteTableExists($database, 'migration_probe_cms'),
        'Rolling back the default history affected the custom migration.',
    );
    expectMigrationIsolation($cmsRepository->getApplied() === [$cmsMigrationName], 'Rolling back the default history changed the custom history.');
    expectMigrationIsolation($cmsRunner->rollback() === [$cmsMigrationName], 'The custom runner did not roll back its own migration.');

    $cliRoot = $temporaryRoot . '/cli';
    $cliPath = $cliRoot . '/database/migrations';
    $cliNamespaceRoot = 'ZaraMigrationCli' . $suffix;
    $cliNamespace = $cliNamespaceRoot . '\\Database\\Migrations';
    $cliMigrationName = writeMigrationFixture($cliPath, $cliNamespace, 'migration_probe_cli');
    $fixtureFiles[] = $cliPath . '/' . $cliMigrationName . '.php';
    $directories[] = $cliRoot;
    $directories[] = $cliRoot . '/database';
    $directories[] = $cliPath;

    $cliContainer = new Container($cliRoot);
    $cliContainer->bindParameter('migrations', ['table' => 'zara_cli_migrations']);
    $console = new ConsoleApplication(
        basePath: $cliRoot,
        appRootNamespace: $cliNamespaceRoot,
        database: $database,
        schema: $schema,
        container: $cliContainer,
    );
    expectMigrationIsolation(runConsoleCommand($console, 'migrate') === 0, 'The configured CLI migration command failed.');
    expectMigrationIsolation(sqliteTableExists($database, 'zara_cli_migrations'), 'Core Application ignored migrations.table from the container.');
    expectMigrationIsolation(
        $database->fetchOne('SELECT migration FROM zara_cli_migrations WHERE migration = ?', [$cliMigrationName]) !== null,
        'The CLI migration was not recorded in its configured history.',
    );
    expectMigrationIsolation(runConsoleCommand($console, 'migrate:rollback') === 0, 'The configured CLI rollback command failed.');
    expectMigrationIsolation(!sqliteTableExists($database, 'migration_probe_cli'), 'The configured CLI rollback did not undo its migration.');

    $moduleRoot = $temporaryRoot . '/module';
    $modulePath = $moduleRoot . '/database/migrations';
    $moduleNamespaceRoot = 'ZaraMigrationModule' . $suffix;
    $moduleNamespace = $moduleNamespaceRoot . '\\Database\\Migrations';
    $moduleMigrationName = writeMigrationFixture($modulePath, $moduleNamespace, 'migration_probe_module');
    $fixtureFiles[] = $modulePath . '/' . $moduleMigrationName . '.php';
    $directories[] = $moduleRoot;
    $directories[] = $moduleRoot . '/database';
    $directories[] = $modulePath;

    putenv('APP_NAMESPACE=' . $moduleNamespaceRoot);
    $_ENV['APP_NAMESPACE'] = $moduleNamespaceRoot;
    $_SERVER['APP_NAMESPACE'] = $moduleNamespaceRoot;

    $moduleContainer = new Container($moduleRoot);
    $moduleContainer->bindParameter('migrations', ['table' => 'zara_module_migrations']);
    $moduleContainer->set(DatabaseInterface::class, $database);
    $moduleContainer->set(RouterInterface::class, new Router());
    MigrationsModule::register($moduleContainer);
    $moduleContainer->define(MigrationIsolationModuleProbe::class, [
        'callable' => MigrationIsolationModuleProbe::class,
        'scope' => 'singleton',
        'public' => true,
    ]);
    $moduleProbe = $moduleContainer->get(MigrationIsolationModuleProbe::class);

    expectMigrationIsolation(
        $moduleProbe->runner->migrate() === [$moduleMigrationName],
        'MigrationsModule did not run the migration from its configured directory and namespace.',
    );
    expectMigrationIsolation(
        array_column($moduleProbe->status->snapshot()['appliedRows'], 'migration') === [$moduleMigrationName],
        'MigrationsModule status did not read the configured history table.',
    );
    expectMigrationIsolation(
        $moduleProbe->runner->rollback() === [$moduleMigrationName],
        'MigrationsModule did not roll back its own configured history.',
    );

    $frameworkMigrationPath = dirname(__DIR__, 3) . '/database/migrations';
    $frameworkScanner = new MigrationFileScanner($frameworkMigrationPath);
    $mediaMigrationName = '2026_12_02_123004_create_media_assets_table';
    expectMigrationIsolation(
        in_array($mediaMigrationName, $frameworkScanner->scan(), true),
        'The existing framework Media migration was not discovered.',
    );
    $frameworkRunner = new MigrationRunner(
        $database,
        $schema,
        $frameworkScanner,
        new MigrationClassResolver('App\\Database\\Migrations', $frameworkMigrationPath),
        $hostRepository,
        new MigrationExecutor(),
    );
    expectMigrationIsolation($frameworkRunner->migrate() === [$mediaMigrationName], 'The existing default migration did not run.');
    expectMigrationIsolation(sqliteTableExists($database, 'media_assets'), 'The existing Media migration did not create its table.');
    expectMigrationIsolation($frameworkRunner->rollback() === [$mediaMigrationName], 'The existing default migration did not roll back.');
    expectMigrationIsolation(!sqliteTableExists($database, 'media_assets'), 'The existing Media migration did not drop its table.');

    echo "Migration isolation tests passed.\n";
} finally {
    if ($oldAppNamespace === false) {
        putenv('APP_NAMESPACE');
    } else {
        putenv('APP_NAMESPACE=' . $oldAppNamespace);
    }
    if ($oldEnvAppNamespace === null) {
        unset($_ENV['APP_NAMESPACE']);
    } else {
        $_ENV['APP_NAMESPACE'] = $oldEnvAppNamespace;
    }
    if ($oldServerAppNamespace === null) {
        unset($_SERVER['APP_NAMESPACE']);
    } else {
        $_SERVER['APP_NAMESPACE'] = $oldServerAppNamespace;
    }

    $database->disconnect();
    foreach ($fixtureFiles as $fixtureFile) {
        if (is_file($fixtureFile)) {
            unlink($fixtureFile);
        }
    }
    rsort($directories);
    foreach ($directories as $directory) {
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}
