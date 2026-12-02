<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Zara\Core\Files\Exceptions\FileStorageException;
use Zara\Core\Files\Exceptions\FileValidationException;
use Zara\Core\Files\File;
use Zara\Core\Files\FileManager;
use Zara\Core\Files\HttpUploadOriginChecker;
use Zara\Core\Files\Interfaces\UploadOriginCheckerInterface;
use Zara\Core\Files\SvgValidator;
use Zara\Core\Storage\DiskInterface;
use Zara\Core\Storage\Exceptions\UnwritableException;

final class MemoryFileDisk implements DiskInterface
{
    /** @var array<string, string> */
    public array $files = [];

    public bool $failWrites = false;

    public bool $failDeletes = false;

    public function read(string $path): string
    {
        return $this->files[$path];
    }

    public function write(string $path, string $contents): void
    {
        $this->files[$path] = $contents;
    }

    public function writeStream(string $path, $stream): void
    {
        if ($this->failWrites) {
            throw new RuntimeException('disk write failed');
        }

        $contents = stream_get_contents($stream);
        if ($contents === false) {
            throw new RuntimeException('stream read failed');
        }
        $this->files[$path] = $contents;
    }

    public function delete(string $path): void
    {
        if ($this->failDeletes) {
            throw new UnwritableException($path);
        }

        unset($this->files[$path]);
    }

    public function exists(string $path): bool
    {
        return isset($this->files[$path]);
    }

    public function size(string $path): int
    {
        return strlen($this->files[$path]);
    }

    public function path(string $path): string
    {
        return '/memory/' . $path;
    }
}

final class StubUploadOriginChecker implements UploadOriginCheckerInterface
{
    public function __construct(private readonly bool $uploaded)
    {
    }

    public function isUploaded(string $tmpPath): bool
    {
        return $this->uploaded;
    }
}

function expectFileManagerTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$tmpPath = tempnam(sys_get_temp_dir(), 'zara-file-manager-');
if ($tmpPath === false) {
    throw new RuntimeException('Unable to create the isolated test upload.');
}

$pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
try {
    file_put_contents($tmpPath, $pdf);
    $file = new File('invoice.pdf', 'client/forged', $tmpPath, UPLOAD_ERR_OK, strlen($pdf));
    $disk = new MemoryFileDisk();
    $manager = new FileManager($disk, new StubUploadOriginChecker(true));
    $stored = $manager->store($file, 'imports', 'invoice');

    expectFileManagerTest($stored->path === 'imports/invoice.pdf', 'Stored relative path is incorrect.');
    expectFileManagerTest($stored->size === strlen($pdf), 'Stored size is incorrect.');
    expectFileManagerTest($stored->mimeType === 'application/pdf', 'Stored MIME type was not detected from content.');
    expectFileManagerTest($stored->originalName === 'invoice.pdf', 'Original filename was not preserved.');
    expectFileManagerTest($stored->hash === hash('sha256', $pdf), 'Stored SHA-256 hash is incorrect.');
    expectFileManagerTest($disk->files[$stored->path] === $pdf, 'The upload was not streamed to the disk.');

    try {
        (new FileManager(new MemoryFileDisk(), new StubUploadOriginChecker(false)))->store($file, 'imports');
        throw new RuntimeException('A non-HTTP upload was accepted.');
    } catch (FileValidationException $exception) {
        expectFileManagerTest(!$exception->getResult()->isValid(), 'Non-HTTP upload exception has no invalid result.');
    }

    foreach ([
        [new File('invoice.txt', 'application/pdf', $tmpPath, UPLOAD_ERR_OK, strlen($pdf)), 5242880],
        [new File('invoice.pdf', 'application/pdf', $tmpPath, UPLOAD_ERR_OK, strlen($pdf)), 1],
        [new File('invoice.png', 'image/png', $tmpPath, UPLOAD_ERR_OK, strlen($pdf)), 5242880],
    ] as [$invalidFile, $maxSize]) {
        try {
            (new FileManager(new MemoryFileDisk(), new StubUploadOriginChecker(true), maxSize: $maxSize))
                ->store($invalidFile, 'imports');
            throw new RuntimeException('An invalid upload passed validation.');
        } catch (FileValidationException $exception) {
            expectFileManagerTest(!$exception->getResult()->isValid(), 'Validation exception has no invalid result.');
        }
    }

    $failingDisk = new MemoryFileDisk();
    $failingDisk->failWrites = true;
    try {
        (new FileManager($failingDisk, new StubUploadOriginChecker(true)))->store($file, 'imports');
        throw new RuntimeException('A failed disk write was reported as successful.');
    } catch (FileStorageException $exception) {
        expectFileManagerTest(
            $exception->getPrevious()?->getMessage() === 'disk write failed',
            'The original disk exception was not preserved.',
        );
    }

    $failingDeleteDisk = new MemoryFileDisk();
    $failingDeleteDisk->failDeletes = true;
    expectFileManagerTest(
        !(new FileManager($failingDeleteDisk, new StubUploadOriginChecker(true)))->delete('imports/invoice.pdf'),
        'A storage exception while deleting was not reported as a failed delete.',
    );

    expectFileManagerTest(
        !(new HttpUploadOriginChecker())->isUploaded($tmpPath),
        'The production upload-origin checker accepted a local test file.',
    );

    $webp = 'RIFF' . pack('V', 4) . 'WEBP';
    file_put_contents($tmpPath, $webp);
    $webpFile = new File('preview.webp', 'image/webp', $tmpPath, UPLOAD_ERR_OK, strlen($webp));
    $webpStored = (new FileManager(new MemoryFileDisk(), new StubUploadOriginChecker(true)))
        ->store($webpFile, 'images');
    expectFileManagerTest($webpStored->mimeType === 'image/webp', 'A WebP upload was not accepted.');

    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>';
    file_put_contents($tmpPath, $svg);
    $svgFile = new File('icon.svg', 'image/svg+xml', $tmpPath, UPLOAD_ERR_OK, strlen($svg));
    $defaultManager = new FileManager(new MemoryFileDisk(), new StubUploadOriginChecker(true));
    expectFileManagerTest(!$defaultManager->validate($svgFile), 'SVG was accepted without explicit configuration.');

    $svgManager = new FileManager(
        new MemoryFileDisk(),
        new StubUploadOriginChecker(true),
        allowedExtensions: ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'webp', 'svg'],
    );
    expectFileManagerTest($svgManager->validate($svgFile), 'A safe SVG was rejected when explicitly allowed.');
    expectFileManagerTest((new SvgValidator())->isSafe($svg), 'A valid SVG failed direct validation.');
    $storedSvg = $svgManager->store($svgFile, 'images');
    expectFileManagerTest($storedSvg->mimeType === 'image/svg+xml', 'A configured safe SVG was not stored.');
    expectFileManagerTest(
        (new SvgValidator())->isSafe(
            '<svg xmlns="http://www.w3.org/2000/svg"><defs><linearGradient id="g"/></defs><rect fill="url(#g)"/></svg>',
        ),
        'An SVG using an internal paint reference was rejected.',
    );

    foreach ([
        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>',
        '<svg xmlns="http://www.w3.org/2000/svg"><image href="https://example.test/x.svg"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><rect fill="url(https://example.test/x.svg#paint)"/></svg>',
        '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject/></svg>',
        '<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"/>',
        '<svg xmlns="http://www.w3.org/2000/svg"><style>@import url(https://example.test/x.css);</style></svg>',
    ] as $unsafeSvg) {
        expectFileManagerTest(!(new SvgValidator())->isSafe($unsafeSvg), 'Unsafe SVG content passed validation.');
    }

    file_put_contents($tmpPath, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    $unsafeSvgFile = new File('unsafe.svg', 'image/svg+xml', $tmpPath, UPLOAD_ERR_OK, filesize($tmpPath));
    expectFileManagerTest(!$svgManager->validate($unsafeSvgFile), 'FileManager accepted unsafe SVG content.');
} finally {
    unlink($tmpPath);
}

echo "FileManager store tests passed.\n";
