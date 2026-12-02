<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Zara\Core\Storage\Exceptions\PathTraversalException;
use Zara\Core\Storage\Exceptions\UnwritableException;
use Zara\Core\Storage\LocalDisk;
use Zara\Core\Storage\PathResolver;

final class FailingReadStream
{
    private int $reads = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        return ++$this->reads === 1 ? 'partial data' : '';
    }

    public function stream_eof(): bool
    {
        return false;
    }
}

function expectStreamTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . '/zara-local-disk-stream-' . bin2hex(random_bytes(8));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Unable to create the isolated test directory.');
}

try {
    $disk = new LocalDisk(new PathResolver($root));
    $source = fopen('php://temp', 'w+b');
    if ($source === false) {
        throw new RuntimeException('Unable to create a test stream.');
    }
    fwrite($source, 'streamed payload');
    rewind($source);
    $disk->writeStream('nested/file.txt', $source);
    fclose($source);
    expectStreamTest($disk->read('nested/file.txt') === 'streamed payload', 'Stream contents were not stored.');

    $disk->write('existing.txt', 'original');
    if (!stream_wrapper_register('zara-failing-read', FailingReadStream::class)) {
        throw new RuntimeException('Unable to register the test stream wrapper.');
    }
    try {
        $brokenSource = fopen('zara-failing-read://source', 'rb');
        if ($brokenSource === false) {
            throw new RuntimeException('Unable to open the failing test stream.');
        }
        try {
            $disk->writeStream('existing.txt', $brokenSource);
            throw new RuntimeException('A source stream that stopped making progress was accepted.');
        } catch (UnwritableException) {
        } finally {
            fclose($brokenSource);
        }
    } finally {
        stream_wrapper_unregister('zara-failing-read');
    }
    expectStreamTest($disk->read('existing.txt') === 'original', 'A failed stream write replaced the destination.');
    expectStreamTest(
        array_values(array_filter(scandir($root), static fn (string $entry): bool => str_ends_with($entry, '.tmp'))) === [],
        'A temporary file remained after a failed stream write.',
    );

    $invalidStreamRejected = false;
    try {
        $disk->writeStream('invalid.txt', 'not a stream');
    } catch (InvalidArgumentException) {
        $invalidStreamRejected = true;
    }
    expectStreamTest($invalidStreamRejected, 'An invalid stream was accepted.');

    $traversalRejected = false;
    try {
        $source = fopen('php://memory', 'rb');
        if ($source === false) {
            throw new RuntimeException('Unable to create an empty stream.');
        }
        $disk->writeStream('../outside.txt', $source);
        fclose($source);
    } catch (PathTraversalException) {
        $traversalRejected = true;
        if (isset($source) && is_resource($source)) {
            fclose($source);
        }
    }
    expectStreamTest($traversalRejected, 'Path traversal was not rejected by stream writing.');
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}

echo "LocalDisk stream tests passed.\n";
