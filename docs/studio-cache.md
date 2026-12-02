# Zara Studio cache

Studio keeps its runtime files outside the framework package, under the host project's private storage directory:

```text
storage/cache/zara/studio/views/
storage/cache/zara/studio/schema/
```

The `views` directory contains compiled Studio templates. The `schema` directory contains short-lived schema snapshots. These directories are owned by Studio and are independent of the application's PSR-16 cache and its general cache-cleanup commands. Studio creates them automatically when its view engine and schema cache are initialized; the application needs no extra configuration or setup step.

Clear only Studio's runtime caches from the authenticated **commands** page at `/studio/commands`, or from the CLI with:

```sh
php bin/console studio:cache-clear
```

The command is registered only when `APP_ENV` is `dev`, `development`, or `local`. It removes the contents of the two Studio cache directories and leaves the directories themselves in place. It does not touch application cache entries, route caches, the compiled container, uploaded files, or framework templates. It refuses to traverse symbolic links in the target path.

The host project must allow its PHP/CLI user to write to `storage/cache/zara/studio` (or its parent `storage` directory, from which Studio creates the cache path). Keep this path private and exclude it from source-control commits and deployment artifacts. Framework source installations can remain read-only.

Legacy generated files under `zara-framework/src/Studio/Resources/cache` are not used by the current Studio runtime. Remove those old artifacts once when upgrading from a version that wrote caches beside the framework code.
