# Zara Studio Feature Catalog

This document is the functional inventory for Zara Studio. The sidebar is navigation for available pages; this catalog also records planned modules without exposing dead-end links.

## Status definitions

- **Completed**: available in the Studio UI.
- **In Progress**: a useful part exists, but the listed workflow is incomplete.
- **Planned**: not implemented yet.

## Dashboard

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| Database overview | Inspect active connection, engine, table/view counts, approximate size and last check | `database.view` | Active Studio database connection | Completed |

## Database Manager

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| Database Explorer | List and open databases; inspect configured connection | `database.view` | MySQL/PostgreSQL server connection | Completed |
| Tables & Structures | List tables, create/drop tables, add and alter columns, indexes, keys and constraints | `database.view`, `database.structure` | SQL account with matching DDL privileges | Completed |
| Data Browser | Search, filter, sort, paginate, inspect, insert, update, delete and export records | `database.data.read`, `database.data.write` | Inspected table and usable key for editing | Completed |
| Schema Designer | Preview and apply table-structure changes; inspect relationships | `database.structure` | Database engine DDL support | Completed |
| Schema Visualizer | View tables, columns, keys, relations and cardinalities; move, zoom, navigate and export diagram | `database.view` | Schema inspection metadata | Completed |
| Query Manager | Build visual queries or execute SQL | `database.query` | Active database connection; SQL account grants | Completed |
| Users & Permissions | Inspect SQL users, roles and grants; create/drop accounts; change passwords; grant/revoke database, schema and table permissions | `database.users` | MySQL/PostgreSQL account-management privileges; SQLite has no SQL accounts | Completed |
| Backup & Restore | Create and download backups; validate and restore a backup | `database.backup`, `database.restore` | Backup format, storage policy and database tools | Planned |
| Database Monitor | Observe connection health, database activity and resource usage | `database.view` | Engine-specific monitoring metadata | Planned |

## Developer Tools

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| Command Center | Run supported development commands | `database.query` | Studio command allowlist | Completed |
| Migrations | Inspect applied/pending migrations; run, roll back and generate migrations | `database.view`, `database.structure` | Application migration files and database connection | Completed |

## Cache Manager

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| Cache Overview | Inspect cache drivers and status | — | Cache subsystem metadata | Planned |
| Cache Pools | Browse configured pools | — | Pool registry | Planned |
| Cache Entries | Inspect and search entries | — | Driver-specific inspection | Planned |
| Cache Statistics | Inspect hits, misses and storage use | — | Cache instrumentation | Planned |
| Clear Cache | Clear selected pools | — | Cache driver clear operation | Planned |
| Cache Configuration | Inspect effective cache settings | — | Configuration reader | Planned |

## Routing Manager

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| Routes List and Details | Search routes and inspect methods, names and handlers | — | Router route table | Planned |
| Route Groups and Parameters | Inspect groups, middleware and parameter constraints | — | Router metadata | Planned |
| Route Cache | Inspect and clear compiled route cache | — | Route-cache lifecycle API | Planned |

## Container Inspector

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| Services and Aliases | Browse service definitions and aliases | — | Container registry metadata | Planned |
| Dependencies and Resolution | Inspect dependencies, resolution status and circular dependencies | — | Container compiler/resolver diagnostics | Planned |

## Profiler

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| Request Overview and Timeline | Inspect request execution and timing | — | Profiler collection | Planned |
| Database Queries | Inspect query timing and failures | — | Query observer data | Planned |
| Memory, Services and Events | Inspect memory, service resolution and events | — | Profiler collectors | Planned |

## Logs Manager

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| Application, Error and Warning Logs | Browse and filter log entries | — | Log readers and configured handlers | Planned |
| Log Details and Files | Inspect entry context and rotate files | — | Safe filesystem access | Planned |

## Configuration Manager

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| Environment and Framework Configuration | Inspect effective configuration values | — | Secret redaction | Planned |
| Application and Services Configuration | Browse application settings and service configuration | — | Configuration/container metadata | Planned |
| Database Configuration | Inspect connection configuration without exposing passwords | `database.view` | Active Studio profile | In Progress |
| Configuration Validation | Check configuration shape and required values | — | Validators for each configuration domain | Planned |

## Diagnostics

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| System and PHP Environment | Inspect runtime, PHP and extensions | — | Safe runtime metadata | Planned |
| Framework Health and Dependencies | Check framework services and dependencies | — | Diagnostic providers | Planned |
| Filesystem and Error Diagnostics | Inspect filesystem permissions and diagnostic reports | — | Restricted filesystem inspection | Planned |

## Studio Security

| Section / feature | Main actions | Permission | Dependencies | Status |
| --- | --- | --- | --- | --- |
| Authentication and Session | Inspect Studio authentication state and session details | `studio.accounts.manage` | Studio identity/session | Planned |
| Access Configuration | Manage Studio administrators and their permissions | `studio.accounts.manage` | Studio credential store | Completed |
| Security Events | Inspect Studio login and access events | `studio.accounts.manage` | Security event recording | Planned |

## Current navigation

The sidebar currently exposes only available pages, grouped under **Workspace**, **Database Manager**, **Developer Tools** and **Configuration**. Sections collapse, the current page's section opens automatically, and entries are filtered by the signed-in administrator's permissions. New modules can register a section through `StudioMenuRegistry`; its route names are resolved when the navigation tree is built.
