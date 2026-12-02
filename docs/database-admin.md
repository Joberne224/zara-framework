# Zara Database Admin (v15)

Zara Database Admin is an opt-in framework module for inspecting and managing MySQL databases, tables, and columns. It uses Zara's `ViewInterface`, `Schema` abstractions, authorization services, CSRF protection, and a MySQL metadata gateway.

For first-time local setup before the `DB_NAME` schema exists, use Studio's separate server-level provisioner at `/studio/databases`; it does not reuse the application's connection. See [Studio database provisioning](studio-database-provisioning.md). The opt-in Database Admin routes documented below continue to manage schemas visible through the application's configured connection.

## Current project setup: YAML routes

This v15 application loads `configuration/routes.yaml` (`routes_file` in `configuration/services.yaml`). The Database Admin routes are registered there under the `project/public/admin/database` prefix. The YAML route loader applies each `name` to the route, so the controller can generate its own links with names such as `zara.database_admin.index`.

The dashboard URL in this project is:

```text
/project/public/admin/database
```

The nine route names used by the module are:

```text
zara.database_admin.index
zara.database_admin.database.create
zara.database_admin.database.drop
zara.database_admin.table.create
zara.database_admin.table.drop
zara.database_admin.column.create
zara.database_admin.column.drop
zara.database_admin.asset.css
zara.database_admin.asset.js
```

Do not add the same module routes through another strategy in the same route registry; duplicate paths and names are not useful and may conflict.

After changing the route or service configuration, refresh the framework caches:

```bash
php bin/console route:clear
php bin/console container:clear --force
```

## Alternative 1: PHP route registrar

For a host application that defines routes imperatively in PHP, call the module registrar from its PHP route file:

```php
use Zara\Database\Admin\AdminModule;

AdminModule::registerRoutes($router, '/project/public/admin/database');
```

The default prefix is `/admin/database`:

```php
AdminModule::registerRoutes($router);
```

This registrar defines the route names listed above.

## Alternative 2: YAML route definitions

The YAML loader supports route names in v15. Add a route group with the same nine methods and names under the host application's chosen prefix. A minimal example is:

```yaml
groups:
  - prefix: 'project/public/admin/database'
    routes:
      - path: '/'
        method: GET
        callable: ['Zara\\Database\\Admin\\Controller\\DatabaseAdminController', 'index']
        name: zara.database_admin.index

      - path: '/databases'
        method: POST
        callable: ['Zara\\Database\\Admin\\Controller\\DatabaseAdminController', 'createDatabase']
        name: zara.database_admin.database.create
```

The application route file in this v15 project contains the complete set, including table, column, and asset endpoints. YAML strings use single backslashes in class names.

## Alternative 3: PHP attributes

The package controller declares a class-level prefix and route-name prefix, with method-level `#[Get]` and `#[Post]` attributes. In a PHP-routed host application, load it with Zara's attribute loader:

```php
use Zara\Core\Routing\Loader\AttributeRouteLoader;
use Zara\Database\Admin\Controller\DatabaseAdminController;

(new AttributeRouteLoader($router))->loadClasses([
    DatabaseAdminController::class,
]);
```

For automatic discovery from YAML, configure the `controllers` scanner with the package controller directory and namespace instead of also declaring the same routes as static YAML entries. Choose one strategy per application.

## View namespace

The controller renders `@zara-database-admin/dashboard`. The v15 template resolver supports registered package namespaces; `configuration/services.yaml` maps the namespace to:

```text
zara-framework/src/Database/Admin/View/
```

The namespace has an isolated compiled-template cache directory. The resolver rejects unregistered namespaces, invalid names, stream wrappers, and path traversal outside the registered package directory.

The project service configuration must bind `Zara\View\Interfaces\TemplateEngineInterface` to `Zara\View\Engine\TemplateEngine`, pass `templateNamespaces` to `TemplateEngineConfig`, and inject the engine using the constructor parameter name `templateEngine` in `View`.

## Authorization

The module fails closed. Access is granted only when the authenticated identity has the `admin` or `role_admin` role, is granted `zara.database_admin.access`, or its ID is explicitly listed in `ZARA_DATABASE_ADMIN_IDS`.

For example, in the application's private `.env` file:

```env
ZARA_DATABASE_ADMIN_IDS=12,19
```

Replace these examples with the intended account IDs. Never commit or publish `.env`.

## Safety and database support

- MySQL is the first supported dialect; unsupported drivers are reported rather than silently treated as MySQL.
- Mutating actions require a valid CSRF token and are checked by the module's authorization guard.
- Database, table, and column identifiers are validated before schema operations.
- Destructive actions require an exact-name confirmation. The active application database is protected from deletion.
- The database account still needs appropriate SQL privileges; use the least privilege needed for the intended administration tasks.
