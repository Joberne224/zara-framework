<?php
declare(strict_types=1);

namespace Zara\Core;

use Symfony\Component\Console\Application as ConsoleApplication;
use Zara\Container\Container;
use Zara\Container\Compiler\Console\ContainerCompileCommand;
use Zara\Container\Compiler\Console\ContainerClearCommand;
use Zara\Container\Compiler\CompiledContainerWriter;
use Zara\Core\Config\Env;
use Zara\Core\Console\StubFileGenerator;
use Zara\Core\Console\StubResolver;
use Zara\Core\LiveServer\LiveServerCommand;
use Zara\Core\Routing\Router;
use Zara\Database\DatabaseInterface;
use Zara\Database\Migrations\Internal\MigrationClassResolver;
use Zara\Database\Migrations\Internal\MigrationExecutor;
use Zara\Database\Migrations\Internal\MigrationFileScanner;
use Zara\Database\Migrations\Internal\MigrationRepository;
use Zara\Database\Migrations\MigrationRunner;
use Zara\Database\Schema\Schema;
use Psr\SimpleCache\CacheInterface;
use Zara\Core\Console\Commands\{
    AboutCommand,
    CacheCleanupCommand,
    ServeCommand,
    MakeControllerCommand,
    MakeMiddlewareCommand,
    MakeMigrationCommand,
    MakeServiceCommand,
    MigrateCommand,
    MigrateRollbackCommand,
    RouteListCommand,
    RouteMatchCommand,
    RouteCacheCommand,
    RouteClearCommand,
    StudioCheckCredentialCommand,
    StudioCacheClearCommand,
    StudioHashPasswordCommand,
};

final class Application extends ConsoleApplication
{
    private readonly StubResolver $stubResolver;
    private readonly StubFileGenerator $fileGenerator;

    public function __construct(
        private readonly string $basePath,
        private readonly ?Router $router = null,
        private readonly ?string $routesFile = null,
        private readonly string $appRootNamespace = 'App',
        private readonly ?DatabaseInterface $database = null,
        private readonly ?Schema $schema = null,
        // Optionnel, même principe que $database/$schema : une CLI qui n'a
        // pas de Container assemblé n'a simplement pas container:compile,
        // exactement comme l'absence de Router prive l'app de route:*.
        private readonly ?Container $container = null,
        private readonly ?string $servicesYamlPath = null,
        private readonly ?string $compiledContainerPath = null,
        private readonly ?CacheInterface $cache = null,
        private readonly ?string $migrationTable = null,
    ) {
        parent::__construct('Zara', '1.0.0');

        $this->stubResolver = new StubResolver(
            appStubsPath: $this->basePath . '/stubs',
            frameworkStubsPath: dirname(__DIR__) . '/stubs',
            appRootNamespace: $this->appRootNamespace,
        );

        $this->fileGenerator = new StubFileGenerator($this->basePath, $this->stubResolver);

        $this->registerCommands();
    }

    private function registerCommands(): void
    {
        $this->addCommands([
            new ServeCommand($this->basePath),
            $this->makeLiveServerCommand(),
            ...$this->makeMakeCommands(),
            ...$this->makeRouteCommands(),
            ...$this->makeMigrationCommands(),
            ...$this->makeContainerCommands(),
            ...$this->makeCacheCommands(),
            ...$this->makeStudioCommands(),
        ]);
    }

    /**
     * Studio's own command line surface. Outside a development environment the
     * tool does not exist, so neither does the way to configure its credential.
     */
    private function makeStudioCommands(): array
    {
        return Env::isDevelopment() ? [
            new StudioHashPasswordCommand(),
            new StudioCheckCredentialCommand($this->basePath),
            new StudioCacheClearCommand($this->basePath),
        ] : [];
    }

    private function makeLiveServerCommand(): LiveServerCommand
    {
        $host = LiveServerCommand::DEFAULT_HOST;
        $appPort = LiveServerCommand::DEFAULT_APP_PORT;
        $ssePort = LiveServerCommand::DEFAULT_SSE_PORT;

        if ($this->container !== null) {
            $parameters = $this->container->getParameterBag();

            if ($parameters->has('live.server.host')) {
                $configuredHost = $this->container->getParameter('live.server.host');
                if (!is_string($configuredHost) || trim($configuredHost) === '') {
                    throw new \LogicException('Parameter "live.server.host" must be a non-empty string.');
                }
                $host = $configuredHost;
            }

            if ($parameters->has('live.server.app_port')) {
                $appPort = $this->configuredLiveServerPort('live.server.app_port');
            }
            if ($parameters->has('live.server.sse_port')) {
                $ssePort = $this->configuredLiveServerPort('live.server.sse_port');
            }
        }

        return new LiveServerCommand($this->basePath, $host, $appPort, $ssePort);
    }

    private function configuredLiveServerPort(string $parameter): int
    {
        $port = $this->container?->getParameter($parameter);

        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new \LogicException(sprintf(
                'Parameter "%s" must be an integer between 1 and 65535.',
                $parameter,
            ));
        }

        return $port;
    }

    private function makeCacheCommands(): array
    {
        if ($this->cache === null) {
            return [];
        }

        return [new CacheCleanupCommand($this->cache)];
    }

    private function makeMakeCommands(): array
    {
        return [
            new MakeControllerCommand($this->fileGenerator),
            new MakeMiddlewareCommand($this->fileGenerator),
            new MakeServiceCommand($this->fileGenerator),
            new MakeMigrationCommand($this->fileGenerator),
            new AboutCommand($this->basePath),
        ];
    }

    private function makeRouteCommands(): array
    {
        if ($this->router === null) {
            return [];
        }

        $commands = [
            new RouteListCommand($this->router),
            new RouteMatchCommand($this->router),
            new RouteClearCommand($this->router),
        ];

        if ($this->routesFile !== null) {
            $commands[] = new RouteCacheCommand($this->router, $this->routesFile);
        }

        return $commands;
    }

    private function makeMigrationCommands(): array
    {
        if ($this->database === null || $this->schema === null) {
            return [];
        }

        // Même source que StubResolver::getAppRootNamespace() : les
        // migrations générées par MakeMigrationCommand et la classe que
        // MigrationClassResolver va chercher à l'exécution doivent
        // s'accorder sur le même namespace racine, sans le dupliquer.
        $migrationNamespace = $this->stubResolver->getAppRootNamespace() . '\\Database\\Migrations';
        $migrationsPath = rtrim($this->basePath, '/') . '/database/migrations';
        $migrationTable = $this->migrationTable;
        if ($migrationTable === null && $this->container !== null && $this->container->hasParameter('migrations')) {
            $migrationConfig = $this->container->getParameter('migrations');
            if (!is_array($migrationConfig)) {
                throw new \LogicException('Container parameter "migrations" must be an array.');
            }
            $migrationTable = $migrationConfig['table'] ?? null;
            if ($migrationTable !== null && !is_string($migrationTable)) {
                throw new \LogicException('Container parameter "migrations.table" must be a string.');
            }
        }

        $runner = new MigrationRunner(
            db: $this->database,
            schema: $this->schema,
            scanner: new MigrationFileScanner($migrationsPath),
            resolver: new MigrationClassResolver($migrationNamespace, $migrationsPath),
            repository: new MigrationRepository(
                $this->database,
                $this->schema,
                $migrationTable ?? MigrationRepository::DEFAULT_TABLE,
            ),
            executor: new MigrationExecutor(),
        );

        return [
            new MigrateCommand($runner),
            new MigrateRollbackCommand($runner),
        ];
    }

    private function makeContainerCommands(): array
    {
        if ($this->container === null || $this->servicesYamlPath === null || $this->compiledContainerPath === null) {
            return [];
        }

        $writer = new CompiledContainerWriter();

        return [
            new ContainerCompileCommand(
                $this->container,
                $this->servicesYamlPath,
                $this->compiledContainerPath,
            ),
            new ContainerClearCommand(
                $writer,
                $this->compiledContainerPath,
            ),
        ];
    }
}
