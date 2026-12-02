<?php

declare(strict_types=1);

namespace Zara\Core\LiveServer;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Starts two processes in parallel:
 *   - Process 1: the app HTTP server (php -S host:appPort)
 *   - Process 2: the SSE server (php -S host:ssePort sse-entrypoint.php)
 *
 * The main process runs the FileWatcher loop, which writes to ChangeSignal
 * whenever a file changes.
 *
 * Both child processes are terminated cleanly on shutdown (Ctrl+C).
 */
#[AsCommand(name: 'serve:live', description: 'Launch the development server with live reload')]
final class LiveServerCommand extends Command
{
    public const DEFAULT_HOST     = 'localhost';
    public const DEFAULT_APP_PORT = 8081;
    public const DEFAULT_SSE_PORT = 8002;

    public function __construct(
        private readonly string $basePath,
        private readonly string $defaultHost = self::DEFAULT_HOST,
        private readonly int $defaultAppPort = self::DEFAULT_APP_PORT,
        private readonly int $defaultSsePort = self::DEFAULT_SSE_PORT,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('host', null, InputOption::VALUE_OPTIONAL, 'Server host', $this->defaultHost)
            ->addOption('port', 'p', InputOption::VALUE_OPTIONAL, 'Application server port', (string) $this->defaultAppPort)
            ->addOption('sse-port', null, InputOption::VALUE_OPTIONAL, 'SSE server port', (string) $this->defaultSsePort);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = new SymfonyStyle($input, $output);
        $host    = (string) $input->getOption('host');
        $appPort = filter_var(
            (string) $input->getOption('port'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]],
        );
        $ssePort = filter_var(
            (string) $input->getOption('sse-port'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 65535]],
        );

        if ($host === '' || $appPort === false || $ssePort === false || $appPort === $ssePort) {
            $io->error('Provide a non-empty host and two distinct ports between 1 and 65535.');

            return Command::FAILURE;
        }

        $config = WatchConfig::default($this->basePath, $host, $appPort, $ssePort);

        if (!is_dir($config->documentRoot)) {
            $io->error("Public directory not found: {$config->documentRoot}");
            return Command::FAILURE;
        }

        $signal = new ChangeSignal($config->signalPath);
        if (file_exists($signal->getPath()) && !unlink($signal->getPath())) {
            $io->error("Unable to clear stale live reload signal: {$signal->getPath()}");

            return Command::FAILURE;
        }

        $appProcess = null;
        $sseProcess = null;

        try {
            $appProcess = $this->startAppServer($config);
            $sseProcess = $this->startSseServer($config);

            usleep(250_000);
            $this->assertProcessRunning($appProcess, 'Application');
            $this->assertProcessRunning($sseProcess, 'SSE');
        } catch (\RuntimeException $exception) {
            $this->terminateProcess($appProcess);
            $this->terminateProcess($sseProcess);
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        // Cleanup is guaranteed even on Ctrl+C.
        $this->registerShutdown($appProcess, $sseProcess, $signal);

        $this->renderBanner($io, $config);

        // Main loop: blocks until the stop signal is received.
        (new FileWatcher(
            config:   $config,
            signal:   $signal,
            onChange: fn(string $file) => $io->writeln(
                sprintf('  <fg=yellow>~</> Changed: <fg=gray>%s</>', $this->relativize($file, $this->basePath))
            ),
        ))->watch();
    }

    // -------------------------------------------------------------------------
    // Processes
    // -------------------------------------------------------------------------

    /** @return resource */
    private function startAppServer(WatchConfig $config): mixed
    {
        $cmd = [
            PHP_BINARY,
            '-S',
            "{$config->host}:{$config->appPort}",
            '-t',
            $config->documentRoot,
            __DIR__ . '/app-entrypoint.php',
        ];

        return $this->openProcess($cmd, [
            'ZARA_DOCUMENT_ROOT' => $config->documentRoot,
            'ZARA_LIVE_SERVER' => '1',
            'ZARA_LIVE_SERVER_HOST' => $config->host,
            'ZARA_LIVE_SERVER_SSE_PORT' => (string) $config->ssePort,
        ]);
    }

    /** @return resource */
    private function startSseServer(WatchConfig $config): mixed
    {
        $autoload = $this->basePath . '/vendor/autoload.php';

        $cmd = [
            PHP_BINARY,
            '-S',
            "{$config->host}:{$config->ssePort}",
            SseHandler::entrypointPath(),
        ];

        // Pass context to sse-entrypoint.php through environment variables
        // rather than CLI arguments.
        return $this->openProcess($cmd, [
            'ZARA_AUTOLOAD'    => $autoload,
            'ZARA_SIGNAL_PATH' => $config->signalPath,
        ]);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     * @return resource
     */
    private function openProcess(array $command, array $env = []): mixed
    {
        $descriptor = [
            0 => ['pipe', 'r'],  // stdin
            1 => ['file', 'php://stdout', 'a'],
            2 => ['file', 'php://stderr', 'a'],
        ];

        $process = proc_open(
            $command,
            $descriptor,
            $pipes,
            null,
            $env === [] ? null : array_replace(getenv(), $env),
        );

        if ($process === false) {
            throw new \RuntimeException(
                'Unable to start process: ' . implode(' ', $command)
            );
        }

        fclose($pipes[0]);

        return $process;
    }

    /** @param resource|null $process */
    private function assertProcessRunning(mixed $process, string $name): void
    {
        if (!is_resource($process) || !proc_get_status($process)['running']) {
            throw new \RuntimeException(
                "{$name} server failed to start. Check whether its port is already in use."
            );
        }
    }

    // -------------------------------------------------------------------------
    // Clean shutdown
    // -------------------------------------------------------------------------

    /**
     * @param resource $appProcess
     * @param resource $sseProcess
     */
    private function registerShutdown(mixed $appProcess, mixed $sseProcess, ChangeSignal $signal): void
    {
        register_shutdown_function(function () use ($appProcess, $sseProcess, $signal): void {
            $this->terminateProcess($appProcess);
            $this->terminateProcess($sseProcess);

            if (file_exists($signal->getPath())) {
                unlink($signal->getPath());
            }
        });
    }

    /** @param resource|null $process */
    private function terminateProcess(mixed $process): void
    {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }

    // -------------------------------------------------------------------------
    // User interface
    // -------------------------------------------------------------------------

    private function renderBanner(SymfonyStyle $io, WatchConfig $config): void
    {
        $extensions = implode(', ', $config->extensions);

        $io->writeln('');
        $io->writeln('  <fg=white;options=bold>Zara Live Server</>');
        $io->writeln('  <fg=gray>────────────────────────────────</>');
        $io->writeln("  <fg=green>✔</> App    : <fg=cyan;options=bold>http://{$config->host}:{$config->appPort}</>");
        $io->writeln("  <fg=green>✔</> SSE    : <fg=cyan>http://{$config->host}:{$config->ssePort}</>");
        $io->writeln("  <fg=gray>  Root   : {$config->documentRoot}</>");
        $io->writeln("  <fg=gray>  Watch  : {$extensions}</>");
        $io->writeln('  <fg=gray>  Press Ctrl+C to stop.</>');
        $io->writeln('');
    }

    private function relativize(string $absolutePath, string $basePath): string
    {
        return ltrim(str_replace($basePath, '', $absolutePath), '/');
    }
}