<?php

declare(strict_types=1);

namespace Zara\Studio\Console;

use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Zara\Core\Config\Env;
use Zara\Core\Console\Commands\AboutCommand;
use Zara\Core\Console\Commands\RouteClearCommand;
use Zara\Core\Console\Commands\RouteListCommand;
use Zara\Core\Console\Commands\StudioCacheClearCommand;
use Zara\Core\Routing\Router;
use Throwable;

/**
 * Runs a deliberately small allowlist of Zara Console commands for Studio.
 * No shell process, free-form arguments, or user-defined command names execute.
 */
final class StudioCommandRunner
{
    private const OUTPUT_LIMIT = 32768;

    /** @var array<string, array{name: string, description: string, mutating: bool, requiresConfirmation: bool}> */
    private const COMMANDS = [
        'about' => [
            'name' => 'about',
            'description' => 'Display the Zara and project environment overview.',
            'mutating' => false,
            'requiresConfirmation' => false,
        ],
        'route:list' => [
            'name' => 'route:list',
            'description' => 'List the routes registered by this project.',
            'mutating' => false,
            'requiresConfirmation' => false,
        ],
        'route:clear' => [
            'name' => 'route:clear',
            'description' => 'Clear the compiled route cache. Zara can rebuild it on the next request.',
            'mutating' => true,
            'requiresConfirmation' => true,
        ],
        'studio:cache-clear' => [
            'name' => 'studio:cache-clear',
            'description' => 'Clear Studio template and schema caches in this project.',
            'mutating' => true,
            'requiresConfirmation' => true,
        ],
    ];

    public function __construct(
        private readonly string $projectRoot,
        private readonly Router $router,
    ) {
    }

    /** @return list<array{name: string, description: string, mutating: bool, requiresConfirmation: bool}> */
    public function commands(): array
    {
        return array_values(self::COMMANDS);
    }

    /** @return array{name: string, description: string, mutating: bool, requiresConfirmation: bool}|null */
    public function command(string $name): ?array
    {
        return self::COMMANDS[$name] ?? null;
    }

    /** @return array{name: string, exitCode: int, success: bool, output: string, truncated: bool} */
    public function run(string $name, bool $confirmed = false): array
    {
        if (!Env::isDevelopment()) {
            throw new \RuntimeException('Studio commands are available only in development environments.');
        }

        $definition = $this->command($name);
        if ($definition === null) {
            throw new \InvalidArgumentException('This command is not available in Studio.');
        }
        if ($definition['requiresConfirmation'] && !$confirmed) {
            throw new \InvalidArgumentException('Explicit confirmation is required for this command.');
        }

        $command = $this->createCommand($name);
        $application = new ConsoleApplication('Zara Studio', '1.0.0');
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $application->addCommand($command);

        $output = new LimitedConsoleOutput(self::OUTPUT_LIMIT);
        try {
            $exitCode = $application->run(new ArrayInput(['command' => $name]), $output);
        } catch (Throwable) {
            return [
                'name' => $name,
                'exitCode' => Command::FAILURE,
                'success' => false,
                'output' => 'The command could not be completed. Check the project configuration and try again.',
                'truncated' => false,
            ];
        }

        return [
            'name' => $name,
            'exitCode' => $exitCode,
            'success' => $exitCode === Command::SUCCESS,
            'output' => $output->content(),
            'truncated' => $output->isTruncated(),
        ];
    }

    private function createCommand(string $name): Command
    {
        return match ($name) {
            'about' => new AboutCommand(
                $this->projectRoot,
                $this->router,
                $this->projectRoot . '/configuration/routes.yaml',
            ),
            'route:list' => new RouteListCommand($this->router),
            'route:clear' => new RouteClearCommand($this->router),
            'studio:cache-clear' => new StudioCacheClearCommand($this->projectRoot),
        };
    }
}
