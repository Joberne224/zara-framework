# File storage and SVG uploads

`FileManager` accepts SVG only when the application explicitly includes `svg`
in its allowed extensions. SVG validation requires PHP's DOM/XML extensions;
without them, SVG validation fails closed. The validator rejects malformed
documents, DTD/entity declarations, scripts, event-handler attributes,
embedded foreign content, animation elements, and external resource
references.

Validation does not make an uploaded SVG safe to serve as an active document.
Keep user uploads outside the public web root. If an application serves an SVG,
it should send at least:

```http
Content-Type: image/svg+xml
X-Content-Type-Options: nosniff
Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox
```

For downloads rather than inline rendering, also send
`Content-Disposition: attachment`. Applications should avoid serving
user-controlled SVG from the same origin as privileged application pages.

## Media library

The optional `Zara\Core\Media\MediaModule` adds a protected `GET /media/{id}`
route and registers the media repository/library services. Register it only
after the application has configured its `DiskInterface`, entity manager,
authentication, authorization, and router. The same application disk service
must be shared with `FileManager`; the media configuration checks that its
media directory resolves outside the configured public root and rejects unsafe
relative paths.

```php
use Zara\Core\Media\MediaModule;
use Zara\Core\Media\MediaStorageConfig;

MediaModule::register($container, new MediaStorageConfig(
    directory: 'media',
    publicRoot: (string) $container->getParameter('root') . '/public',
));
```

`MediaStorageConfig` has no framework default. Applications must choose a
private directory explicitly; the module does not install a global disk or
write uploads under `public/`. Configure `FileManager` to allow `svg` as well
if `allowSvg` is enabled. SVG remains disabled by default.

The media entity maps to `media_assets`. This framework package has no
application migration directory, so the host application must create the table
in its own migrations before using the library:

```php
use Zara\Database\Schema\Blueprint;
use Zara\Database\Schema\Schema;

Schema::create('media_assets', static function (Blueprint $table): void {
    $table->id();
    $table->string('owner_id', 191);
    $table->string('path', 1024);
    $table->string('original_name', 255);
    $table->string('mime_type', 127);
    $table->bigInteger('size')->unsigned();
    $table->string('sha256', 64);
    $table->integer('width')->nullable();
    $table->integer('height')->nullable();
    $table->string('thumbnail_path', 1024)->nullable();
    $table->dateTime('created_at');
});
```

The media endpoint requires an authenticated identity and the `media.read`
permission. Owners can read their own media; `media.read.any` additionally
permits access to another owner's record. Authorization voters receive the
asset as the subject for the `media.read` decision. The route uses the
framework's `AuthMiddleware`; `MediaModule` does not use Studio authentication.
When GD is unavailable,
uploads and metadata storage continue, but thumbnail generation is skipped.
