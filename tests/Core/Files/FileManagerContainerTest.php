<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Zara\Bootstrap\Application;
use Zara\Container\Container;
use Zara\Core\Files\FileManager;
use Zara\Core\Files\HttpUploadOriginChecker;
use Zara\Core\Files\Interfaces\FileManagerInterface;
use Zara\Core\Storage\DiskInterface;

final class ContainerTestDisk implements DiskInterface
{
    public function read(string $path): string { return ''; }

    public function write(string $path, string $contents): void {}

    public function writeStream(string $path, $stream): void {}

    public function delete(string $path): void {}

    public function exists(string $path): bool { return false; }

    public function size(string $path): int { return 0; }

    public function path(string $path): string { return $path; }
}

function expectFileContainerTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$projectRoot = sys_get_temp_dir() . '/zara-files-container-' . bin2hex(random_bytes(8));
if (!mkdir($projectRoot, 0700)) {
    throw new RuntimeException('Unable to create the isolated container project.');
}

try {
    $application = new Application($projectRoot);
    $application->configure(static function (Container $container): void {
        $container->define(DiskInterface::class, [
            'callable' => ContainerTestDisk::class,
            'scope' => 'singleton',
            'public' => true,
        ]);
    });

    $container = $application->boot();
    $manager = $container->get(FileManagerInterface::class);
    expectFileContainerTest($manager instanceof FileManager, 'The FileManager interface is not wired.');

    $checker = (new ReflectionProperty(FileManager::class, 'uploadOriginChecker'))->getValue($manager);
    expectFileContainerTest($checker instanceof HttpUploadOriginChecker, 'The production upload checker is not wired.');
} finally {
    rmdir($projectRoot);
}

echo "FileManager container tests passed.\n";
