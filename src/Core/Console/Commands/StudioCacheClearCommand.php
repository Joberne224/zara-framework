<?php

declare(strict_types=1);

namespace Zara\Core\Console\Commands;

use FilesystemIterator;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Zara\Core\Config\Env;
use Zara\Studio\Http\StudioResources;

#[AsCommand(name: 'studio:cache-clear', description: 'Clear Studio template and schema caches')]
final class StudioCacheClearCommand extends Command
{
    public function __construct(private readonly string $projectRoot)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!Env::isDevelopment()) {
            $io->error('This command is available only in development environments.');

            return Command::FAILURE;
        }

        try {
            $viewFiles = $this->clearDirectory(StudioResources::viewCachePath($this->projectRoot));
            $schemaFiles = $this->clearDirectory(StudioResources::schemaCachePath($this->projectRoot));
        } catch (\Throwable $exception) {
            $io->error('Studio cache clearing failed: ' . $exception->getMessage());

            return Command::FAILURE;
        }

        $io->definitionList(
            ['View cache files removed' => (string) $viewFiles],
            ['Schema cache files removed' => (string) $schemaFiles],
        );
        $io->success(sprintf('Studio caches cleared. %d file(s) removed.', $viewFiles + $schemaFiles));

        return Command::SUCCESS;
    }

    private function clearDirectory(string $directory): int
    {
        $root = realpath($this->projectRoot);
        if ($root === false) {
            throw new RuntimeException('The project root does not exist.');
        }

        $root = rtrim($root, DIRECTORY_SEPARATOR);
        $prefix = $root . DIRECTORY_SEPARATOR;
        if (!str_starts_with($directory, $prefix)) {
            throw new RuntimeException('Refusing to clear a Studio cache outside the project root.');
        }

        $relativePath = substr($directory, strlen($prefix));
        $currentPath = $root;
        foreach (explode(DIRECTORY_SEPARATOR, $relativePath) as $segment) {
            $currentPath .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($currentPath)) {
                throw new RuntimeException(sprintf(
                    'Refusing to clear Studio cache through symbolic link "%s".',
                    $currentPath,
                ));
            }
        }

        if (!file_exists($directory)) {
            return 0;
        }
        if (!is_dir($directory)) {
            throw new RuntimeException(sprintf('Studio cache path "%s" is not a directory.', $directory));
        }

        return $this->removeContents($directory);
    }

    private function removeContents(string $directory): int
    {
        $removed = 0;
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            $path = $entry->getPathname();

            if ($entry->isLink()) {
                if (!unlink($path)) {
                    throw new RuntimeException(sprintf('Unable to remove symbolic link "%s".', $path));
                }
                ++$removed;
                continue;
            }

            if ($entry->isDir()) {
                $removed += $this->removeContents($path);
                if (!rmdir($path)) {
                    throw new RuntimeException(sprintf('Unable to remove cache directory "%s".', $path));
                }
                continue;
            }

            if (!unlink($path)) {
                throw new RuntimeException(sprintf('Unable to remove cache file "%s".', $path));
            }
            ++$removed;
        }

        return $removed;
    }
}
