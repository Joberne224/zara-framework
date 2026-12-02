# Zara Database Admin

An optional schema administration module shipped with Zara Framework. The controller uses `ViewInterface`, Zara authorization, and `Database\Schema\Schema`. Its templates and partials live in `View/`, package assets in `Resources/`, and MySQL-specific metadata operations in `Driver/`.

See [`docs/database-admin.md`](../../../docs/database-admin.md) for activation, the `@zara-database-admin` view namespace, authorization, and safety controls.

The module can be registered with the PHP `AdminModule` registrar, declared as YAML routes, or loaded through the controller's PHP route attributes. Select exactly one route strategy in a given application to avoid duplicate routes.
