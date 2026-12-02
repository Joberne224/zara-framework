<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Zara\Core\Media\MediaStorageConfig;
use Zara\Core\Media\MediaAsset;
use Zara\Core\Media\MediaModule;
use Zara\Core\Media\MediaThumbnailer;
use Zara\Container\Container;
use Zara\Auth\GenericIdentity;
use Zara\Auth\Interfaces\AuthenticationInterface;
use Zara\Auth\Interfaces\IdentityInterface;
use Zara\Authorization\Interfaces\AuthorizationInterface;
use Zara\Core\Files\File;
use Zara\Core\Files\FileManager;
use Zara\Core\Files\Interfaces\FileInterface;
use Zara\Core\Files\Interfaces\FileManagerInterface;
use Zara\Core\Files\Interfaces\UploadOriginCheckerInterface;
use Zara\Core\Files\StoredFile;
use Zara\Core\Http\Middleware\AuthMiddleware;
use Zara\Core\Media\MediaAccessController;
use Zara\Core\Media\MediaRepository;
use Zara\Core\Media\MediaLibrary;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Core\Storage\LocalDisk;
use Zara\Core\Storage\PathResolver;
use Zara\Database\SqliteConfig;
use Zara\Database\SqliteDatabase;
use Zara\Database\Schema\Schema;
use Zara\Database\Migrations\Internal\MigrationClassResolver;
use Zara\Database\Migrations\Internal\MigrationFileScanner;
use Zara\Database\Migrations\Migration;
use Zara\Entity\AttributeHydrator;
use Zara\Entity\Casting\CasterRegistry;
use Zara\Entity\EntityManager;
use Zara\Entity\EntityServices;
use Zara\Entity\Relation\PivotWriter;
use Zara\Entity\Relation\RelationLoader;
use Zara\Entity\ScalarCaster;
use Zara\Entity\TrackedHydrator;
use Zara\Core\Routing\Router;
use Zara\Entity\Metadata\MetadataFactory;

final class MediaTestUploadOriginChecker implements UploadOriginCheckerInterface
{
    public function isUploaded(string $tmpPath): bool
    {
        return true;
    }
}

final class MediaTestFileManager implements FileManagerInterface
{
    public int $storeCalls = 0;

    public function store(FileInterface $file, string $destination, ?string $filename = null): StoredFile
    {
        $this->storeCalls++;
        throw new RuntimeException('The file manager should not be called for an oversized image.');
    }

    public function validate(FileInterface $file): bool { return true; }

    public function delete(string $path): bool { return true; }
}

final class MediaTestAuthentication implements AuthenticationInterface
{
    public function __construct(private ?IdentityInterface $identity)
    {
    }

    public function authenticate(string $identifier, string $password): bool { return false; }

    public function check(): bool { return $this->identity !== null; }

    public function user(): ?IdentityInterface { return $this->identity; }

    public function logout(): void { $this->identity = null; }
}

final class MediaTestAuthorization implements AuthorizationInterface
{
    public function __construct(private readonly bool $allowed)
    {
    }

    public function isGranted(IdentityInterface $identity, string $permission, ?object $subject = null): bool
    {
        return $this->allowed && $permission === 'media.read';
    }

    public function hasAnyRole(IdentityInterface $identity, array $roles): bool
    {
        return false;
    }
}

function expectMediaTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$root = sys_get_temp_dir() . '/zara-media-' . bin2hex(random_bytes(8));
$publicRoot = $root . '/public';
$privateRoot = $root . '/private';
mkdir($publicRoot, 0700, true);
mkdir($privateRoot, 0700, true);
$uploadPath = null;
$storedPath = null;
$thumbnailPath = null;
$database = null;

try {
    $config = new MediaStorageConfig('media', $publicRoot);
    $config->assertPrivate(new LocalDisk(new PathResolver($privateRoot)));

    $metadataFactory = new MetadataFactory();
    $metadata = $metadataFactory->metadataFor(MediaAsset::class);
    expectMediaTest($metadata->table === 'media_assets', 'Media entity table mapping is incorrect.');
    expectMediaTest(
        isset($metadata->columnToProperty['owner_id'], $metadata->columnToProperty['sha256']),
        'Media entity columns are missing from the mapping.',
    );
    foreach ($metadata->columnToProperty as $property) {
        expectMediaTest($property->isReadOnly(), 'Media entity properties must be readonly.');
    }

    $router = new Router();
    $container = new Container($root);
    $container->set(RouterInterface::class, $router);
    MediaModule::register($container, $config);
    expectMediaTest($router->hasRoute('media.show'), 'The protected media route was not registered.');
    expectMediaTest($router->hasRoute('media.thumbnail'), 'The media thumbnail route was not registered.');
    foreach ($router->getRoutes() as $route) {
        if (str_starts_with((string) $route['handler'], MediaAccessController::class . '::')) {
            expectMediaTest(
                in_array(AuthMiddleware::class, $route['middlewares'], true),
                'A media route is missing authentication middleware.',
            );
        }
    }

    try {
        $config->assertPrivate(new LocalDisk(new PathResolver($publicRoot)));
        throw new RuntimeException('Media storage inside the public root was accepted.');
    } catch (InvalidArgumentException $exception) {
        expectMediaTest(
            str_contains($exception->getMessage(), 'outside the public web root'),
            'The public-root rejection had an unexpected error.',
        );
    }

    try {
        new MediaStorageConfig('../public', $publicRoot);
        throw new RuntimeException('A traversing media directory was accepted.');
    } catch (InvalidArgumentException) {
    }

    if (!extension_loaded('gd')) {
        expectMediaTest(
            (new MediaThumbnailer())->create(
                new LocalDisk(new PathResolver($privateRoot)),
                'source.png',
                'media/thumbnail.jpg',
                40000000,
            ) === null,
            'Thumbnail generation did not skip cleanly when GD is unavailable.',
        );
    }

    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        echo "Skipping media persistence integration: pdo_sqlite is unavailable.\n";
    } else {
    $database = new SqliteDatabase(new SqliteConfig(':memory:'));
    $database->connect();
    $schema = Schema::forDatabase($database);
    $migrationsPath = dirname(__DIR__, 3) . '/database/migrations';
    $migrationNamespace = 'App\\Database\\Migrations';
    $scanner = new MigrationFileScanner($migrationsPath);
    $migrationName = '2026_12_02_123004_create_media_assets_table';
    expectMediaTest(
        in_array($migrationName, $scanner->scan(), true),
        'The media assets migration was not discovered.',
    );
    $migration = (new MigrationClassResolver($migrationNamespace, $migrationsPath))
        ->resolve($scanner->pathFor($migrationName), $migrationName);
    expectMediaTest($migration instanceof Migration, 'The resolved migration has an unexpected type.');
    $migration->up($database, $schema);

    $hydrator = new AttributeHydrator($metadataFactory, new ScalarCaster(), new CasterRegistry());
    $trackedHydrator = new TrackedHydrator($hydrator, $metadataFactory);
    $relationLoader = new RelationLoader($database, $metadataFactory, $trackedHydrator);
    $hydrator->setRelationLoader($relationLoader);
    $entities = new EntityManager(new EntityServices(
        $database,
        $hydrator,
        $metadataFactory,
        $trackedHydrator,
        $relationLoader,
        new PivotWriter($database),
    ));

    $disk = new LocalDisk(new PathResolver($privateRoot));
    $config = new MediaStorageConfig('media', $publicRoot, createThumbnails: false);
    $repository = new MediaRepository($entities, $database, $metadataFactory);
    $fileManager = new FileManager($disk, new MediaTestUploadOriginChecker());

    $largeImagePath = tempnam(sys_get_temp_dir(), 'zara-media-large-image-');
    if ($largeImagePath === false) {
        throw new RuntimeException('Unable to create an oversized image test file.');
    }
    try {
        $pngHeader = "\x89PNG\r\n\x1a\n"
            . pack('N', 13) . 'IHDR'
            . pack('N', 4100) . pack('N', 4000)
            . chr(8) . chr(2) . chr(0) . chr(0) . chr(0)
            . pack('N', 0);
        file_put_contents($largeImagePath, $pngHeader);
        $largeImage = new File('large.png', 'image/png', $largeImagePath, UPLOAD_ERR_OK, strlen($pngHeader));
        $countingFileManager = new MediaTestFileManager();
        $limitedLibrary = new MediaLibrary(
            $countingFileManager,
            $disk,
            $repository,
            new MediaStorageConfig('media', $publicRoot, maxImagePixels: 16000000),
            new MediaThumbnailer(),
        );

        try {
            $limitedLibrary->store($largeImage, new GenericIdentity(42));
            throw new RuntimeException('An oversized image was accepted.');
        } catch (InvalidArgumentException $exception) {
            expectMediaTest(
                str_contains($exception->getMessage(), 'pixel limit'),
                'Oversized image rejection used an unexpected error.',
            );
        }
        expectMediaTest(
            $countingFileManager->storeCalls === 0,
            'An oversized image reached FileManager before it was rejected.',
        );
    } finally {
        unlink($largeImagePath);
    }

    $uploadPath = tempnam(sys_get_temp_dir(), 'zara-media-upload-');
    if ($uploadPath === false) {
        throw new RuntimeException('Unable to create a media test upload.');
    }

    $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    file_put_contents($uploadPath, $pdf);
    $upload = new File('document.pdf', 'application/pdf', $uploadPath, UPLOAD_ERR_OK, strlen($pdf));
    $owner = new GenericIdentity(42);
    $library = new MediaLibrary($fileManager, $disk, $repository, $config, new MediaThumbnailer());
    $asset = $library->store($upload, $owner);
    $storedPath = $asset->path;

    expectMediaTest($asset->id !== null, 'The media record was not persisted.');
    expectMediaTest($asset->ownerId === '42', 'The media owner was not persisted.');
    expectMediaTest($asset->sha256 === hash('sha256', $pdf), 'The media hash was not persisted.');
    expectMediaTest(
        $library->findOwned($asset->id, $owner)?->path === $asset->path,
        'The media repository could not retrieve the owner-scoped record.',
    );

    $authorizedController = new MediaAccessController(
        new MediaTestAuthentication($owner),
        new MediaTestAuthorization(true),
        $repository,
        $disk,
    );
    $mediaResponse = $authorizedController->show((string) $asset->id);
    expectMediaTest($mediaResponse->getStatusCode() === 200, 'An authorized owner could not read media.');
    expectMediaTest($mediaResponse->getHeader('X-Content-Type-Options') === 'nosniff', 'Media response is missing nosniff.');
    expectMediaTest($mediaResponse->getHeader('Content-Disposition') === 'attachment', 'Non-image media was not served as an attachment.');
    expectMediaTest($mediaResponse->getBody()->getContents() === $pdf, 'The media endpoint returned incorrect contents.');

    $deniedController = new MediaAccessController(
        new MediaTestAuthentication($owner),
        new MediaTestAuthorization(false),
        $repository,
        $disk,
    );
    expectMediaTest(
        $deniedController->show((string) $asset->id)->getStatusCode() === 404,
        'An unauthorized identity was able to read media.',
    );

    if (!extension_loaded('gd')) {
        echo "Skipping media thumbnail route tests: ext-gd is unavailable.\n";
    } else {
        $thumbnailImage = imagecreatetruecolor(1, 1);
        if ($thumbnailImage === false) {
            throw new RuntimeException('Unable to allocate the media thumbnail fixture.');
        }
        ob_start();
        $encoded = imagejpeg($thumbnailImage);
        $thumbnailContents = ob_get_clean();
        imagedestroy($thumbnailImage);
        if (!$encoded || $thumbnailContents === false) {
            throw new RuntimeException('Unable to encode the media thumbnail fixture.');
        }

        $thumbnailPath = 'media/test-thumbnail.jpg';
        $disk->write($thumbnailPath, $thumbnailContents);
        $thumbnailAsset = $repository->save(new MediaAsset(
            ownerId: '42',
            path: $asset->path,
            originalName: $asset->originalName,
            mimeType: $asset->mimeType,
            size: $asset->size,
            sha256: $asset->sha256,
            thumbnailPath: $thumbnailPath,
            createdAt: date('Y-m-d H:i:s'),
        ));
        if (!$thumbnailAsset instanceof MediaAsset || $thumbnailAsset->id === null) {
            throw new RuntimeException('The thumbnail media record was not persisted.');
        }

        $thumbnailResponse = $authorizedController->thumbnail((string) $thumbnailAsset->id);
        expectMediaTest($thumbnailResponse->getStatusCode() === 200, 'The owner could not read the media thumbnail.');
        expectMediaTest($thumbnailResponse->getHeader('Content-Type') === 'image/jpeg', 'Thumbnail MIME type is incorrect.');
        expectMediaTest(
            $thumbnailResponse->getHeader('Content-Disposition') === 'inline',
            'The thumbnail was not served inline.',
        );
        expectMediaTest(
            $thumbnailResponse->getHeader('X-Content-Type-Options') === 'nosniff',
            'Thumbnail response is missing nosniff.',
        );

        $otherOwnerController = new MediaAccessController(
            new MediaTestAuthentication(new GenericIdentity(99)),
            new MediaTestAuthorization(true),
            $repository,
            $disk,
        );
        expectMediaTest(
            $otherOwnerController->thumbnail((string) $thumbnailAsset->id)->getStatusCode() === 404,
            'Another owner was able to read the media thumbnail.',
        );
        expectMediaTest(
            $authorizedController->thumbnail((string) $asset->id)->getStatusCode() === 404,
            'A media asset without a thumbnail did not return 404.',
        );
        $missingThumbnailAsset = $repository->save(new MediaAsset(
            ownerId: '42',
            path: $asset->path,
            originalName: $asset->originalName,
            mimeType: $asset->mimeType,
            size: $asset->size,
            sha256: $asset->sha256,
            thumbnailPath: 'media/missing-thumbnail.jpg',
            createdAt: date('Y-m-d H:i:s'),
        ));
        if (!$missingThumbnailAsset instanceof MediaAsset || $missingThumbnailAsset->id === null) {
            throw new RuntimeException('The missing-thumbnail fixture was not persisted.');
        }
        expectMediaTest(
            $authorizedController->thumbnail((string) $missingThumbnailAsset->id)->getStatusCode() === 404,
            'A media record with a missing thumbnail file did not return 404.',
        );
    }

    $migration->down($database, $schema);
    expectMediaTest(
        $database->fetchColumn(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?",
            ['media_assets'],
        ) === null,
        'The media assets migration did not drop its table.',
    );
    }
} finally {
    if ($thumbnailPath !== null && isset($disk) && $disk->exists($thumbnailPath)) {
        $disk->delete($thumbnailPath);
    }
    if ($storedPath !== null && isset($disk) && $disk->exists($storedPath)) {
        $disk->delete($storedPath);
    }
    if ($uploadPath !== null && is_file($uploadPath)) {
        unlink($uploadPath);
    }
    if (isset($database)) {
        $database->disconnect();
    }
    if (is_dir($privateRoot . '/media')) {
        rmdir($privateRoot . '/media');
    }
    rmdir($privateRoot);
    rmdir($publicRoot);
    rmdir($root);
}

echo "Media storage tests passed.\n";
