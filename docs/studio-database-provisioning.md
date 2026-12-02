# Studio database provisioning

Studio connects directly to a selected database using a session-only connection profile. The profile is independent of the application's `DB_NAME` and database credentials. Studio also supports optional, separate MySQL and PostgreSQL server-level accounts for database inventory and provisioning.

## First-time local setup

1. Set `APP_ENV=dev` and open `/studio`. On first use, create a Studio username and password in the form. Zara hashes the password and saves the credentials to `storage/credentials.php`; no manual hash generation is needed. Existing `STUDIO_USER` and `STUDIO_PASSWORD_HASH` environment credentials remain supported and take precedence when both are set.
2. To connect to an existing database, open **connection** in Studio and enter its driver, host, port, database name, username, and password. SQLite uses a file path instead of server credentials. Remote MySQL/PostgreSQL connections require a trusted TLS CA certificate.

   Connection credentials are stored in the server-side Studio session only. They are never put in URLs or written to the application's environment. Signing out clears the selected connection.

3. To list or create MySQL databases at server level, optionally configure a dedicated account in the private local environment file:

   ```dotenv
   STUDIO_MYSQL_ADMIN_HOST=127.0.0.1
   STUDIO_MYSQL_ADMIN_PORT=3306
   STUDIO_MYSQL_ADMIN_USER=zara_dev_admin
   STUDIO_MYSQL_ADMIN_PASS=replace-with-a-local-secret
   ```

   The account must be allowed to connect from the configured host and create databases. To show the inventory, it also needs `SHOW DATABASES` or privileges on each database that should be visible. Database deletion additionally requires the MySQL `DROP` privilege. Keep these credentials out of source control. They are intentionally separate from the application's runtime account. If MySQL is remote, also set `STUDIO_MYSQL_ADMIN_SSL_CA` to the trusted CA certificate path; remote MySQL connections require verified TLS. These server-level credentials are not used by the table browser.

4. To list or create PostgreSQL databases, optionally configure a separate PostgreSQL server account:

   ```dotenv
   STUDIO_PG_ADMIN_HOST=127.0.0.1
   STUDIO_PG_ADMIN_PORT=5432
   STUDIO_PG_ADMIN_USER=zara_dev_admin
   STUDIO_PG_ADMIN_PASS=replace-with-a-local-secret
   ```

   Studio connects this account to the maintenance database `postgres`, never to the application's selected database. Grant only the server privileges needed for inventory, `CREATEDB`, and ownership of databases the account must drop. Remote connections require `STUDIO_PG_ADMIN_SSL_CA` with the trusted server CA certificate; certificate verification stays enabled. Table and column changes continue to use the active Studio connection and its permissions.

5. Open `/studio`, sign in, choose **connection**, and select **Test and connect**. Studio's table browser and schema editor then use that direct connection; `DB_NAME` is unchanged.
6. To create a database first, choose **databases**, select the MySQL or PostgreSQL server inventory, create it through the matching optional server-level account, then connect to it through **connection**.

## Database inventory

The `/studio/databases` dashboard shows the active PostgreSQL or SQLite connection when one is selected. Otherwise, or through the server-inventory links, it can list MySQL or PostgreSQL databases using their separate dedicated accounts. MySQL reports table/view counts, character set, collation, and estimated storage. PostgreSQL reports database size in inventory; table counts are shown for the selected database only because PostgreSQL cannot query another database's catalogs through the current connection. Storage figures are estimates, not billing or quota values. The selected session connection remains separate from either server-level provisioner.

If a database name is visible but outside the identifier format supported by Zara Database Admin, Studio lists it as unavailable for management rather than generating a link that could not be safely handled. The inventory is read-only; creating a database remains an explicit form submission protected by Studio login and CSRF.

## Connection and permission boundaries

The table browser builds a driver-specific `DatabaseInterface` from the selected profile, with matching schema inspectors, schema grammars, and SQL quoting. Table and column changes use the active Studio connection. MySQL and PostgreSQL server inventory/creation use their own dedicated server-level accounts and never fall back to application credentials.

## SQL query workspace

The **SQL queries** page runs one SQL statement at a time against the active Studio connection, including MySQL, PostgreSQL, and SQLite. Every run requires Studio's CSRF token and an explicit confirmation because statements may modify or delete data. Result sets display at most 200 rows, and individual cells are limited to 20 KiB; add a `LIMIT` clause for large queries. Query text is limited to 64 KiB.

These defaults can be changed in `.env` with positive integer values:

```dotenv
STUDIO_MAX_QUERY_BYTES=65536
STUDIO_MAX_DISPLAY_ROWS=200
STUDIO_MAX_DISPLAY_CELL_BYTES=20000
```

The query-size limit is enforced on the server in bytes and is also passed to the browser's textarea length limit. Invalid configured values prevent the SQL workspace from running rather than silently reverting to defaults.

Operations depend on the privileges of the selected SQL account. Grant only what the developer intentionally needs; server-level accounts need `CREATE`/`CREATEDB` for database creation and visibility privileges to list databases. Database deletion additionally requires the relevant engine ownership/privileges. Studio does not issue grants, change users, or elevate privileges. New tables begin with one first-column integer primary key and auto-increment enabled by default; its name, integer size, and auto-increment setting are editable. Additional columns cannot be auto-incrementing. When auto-increment is off, the primary-key value can be entered manually; integer row fields use a numeric input with stepper controls where the browser supports them. The schema builder creates tables and adds columns using the active engine's grammar, with common types plus binary/blob columns (`VARBINARY`/`BLOB` on MySQL, `BYTEA` on PostgreSQL, and `BLOB` on SQLite). MySQL and PostgreSQL also offer geometry columns; PostgreSQL geometry and geography require PostGIS to be installed in the selected database. Spatial column choices are not offered for SQLite because Studio does not install or configure a spatial extension. The builder supports nullability, defaults, and per-column uniqueness, shows generated SQL, and requires a separate confirmation before applying changes. Destructive schema editing and foreign-key/index management are not part of this first pass.

Studio routes are registered only in development and require Studio's separate login. Connection changes and schema writes additionally validate CSRF. The application's own production database configuration remains unchanged; Studio itself is not registered in production.

## Troubleshooting

- **MySQL configuration message:** check the `STUDIO_MYSQL_ADMIN_*` variables. **PostgreSQL configuration message:** check `STUDIO_PG_ADMIN_HOST`, `STUDIO_PG_ADMIN_PORT`, `STUDIO_PG_ADMIN_USER`, and `STUDIO_PG_ADMIN_PASS` in the PHP process environment. Do not use the application's DB credentials as a fallback.
- **MySQL refused the Studio account (1045):** verify the dedicated account's username and password, and confirm that MySQL has an account entry for the configured connection host (for example, `'user'@'localhost'` versus `'user'@'127.0.0.1'`). Do not grant extra privileges until the account can authenticate.
- **Privilege error:** ask the database administrator to provide a dedicated development account permitted to list and create databases; Studio cannot bypass SQL permissions.
- **Remote TLS configuration:** use `STUDIO_MYSQL_ADMIN_SSL_CA` for MySQL or `STUDIO_PG_ADMIN_SSL_CA` for PostgreSQL with the trusted server CA certificate. Do not disable certificate verification.
- **Tables unavailable in Studio:** use **connection** to select the intended driver and database. Check that the selected account can read schema metadata.
