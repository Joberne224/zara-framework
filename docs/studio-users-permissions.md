# Studio users and permissions

The **Users & permissions** page keeps two identity systems separate:

- Studio administrators sign in to Studio. Their password hashes and individual permission lists are stored in `storage/credentials.php`.
- Database users and roles belong to MySQL or PostgreSQL. Studio lists their visible grants and, when the connected SQL account has enough server privileges, can create accounts, change passwords, grant or revoke supported privileges, and drop accounts. These operations use CSRF protection and the `database.users` Studio permission. SQLite has no SQL accounts; access is controlled by operating system file permissions.

The existing one-account `storage/credentials.php` format is read as a legacy administrator and is rewritten in the multi-account format on the first account change. The existing `STUDIO_USER` and `STUDIO_PASSWORD_HASH` environment account remains supported and can coexist with additional accounts stored in the credentials file. The environment account itself is edited through environment configuration and is not changed by the Studio account screen.

Each Studio administrator has an independent permission set:

| Permission | Description |
| --- | --- |
| `database.view` | View databases and schema overview |
| `database.create` | Create databases |
| `database.delete` | Delete databases |
| `database.structure` | Create, alter and delete table structures |
| `database.data.read` | Read and export table data |
| `database.data.write` | Insert, update and delete table data |
| `database.query` | Run Studio SQL and command tools |
| `database.backup` | Backup permission reserved for backup support |
| `database.restore` | Restore permission reserved for restore support |
| `database.users` | Inspect and manage SGBD accounts and grants |
| `studio.accounts.manage` | Create Studio administrators, set their permissions, reset their passwords and delete accounts |

New initial administrators receive the comma-separated permission list from `STUDIO_PERMISSIONS`. Leave it empty to grant all listed permissions. Example:

```dotenv
STUDIO_PERMISSIONS=database.view,database.data.read,database.users,studio.accounts.manage
```

The account management screen lets an administrator set permissions per Studio account. At least one administrator must keep `studio.accounts.manage`; this prevents locking every administrator out. Changes to permissions apply on the next request. Passwords must be 12–72 bytes. New usernames use letters, digits, dots, dashes and underscores.

Database user operations are limited by the privileges of the active SQL account. MySQL supports database and table grants; PostgreSQL supports database, schema and table grants in the connected database. The active SQL account cannot be dropped or have its password changed from its own session. PostgreSQL may reject dropping a role that still owns objects or has dependent grants. SQL account management is not available for SQLite.

`database.backup` and `database.restore` are listed for future backup and restore workflows; those actions are not implemented yet.
