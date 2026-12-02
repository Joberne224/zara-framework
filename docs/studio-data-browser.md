# Studio data browser

Studio's table list opens a data grid for each table. From the grid, developers can add a row with a schema-aware form, edit or delete rows by primary key, filter and sort results, and generate sample rows for a local playground.

Sample generation appends between 1 and 100 rows in a single transaction. It never replaces or deletes existing data, and the form requires confirmation before insertion. Generated values follow the inspected column types, defaults, and required foreign keys where possible. If a required value cannot be generated or a database constraint rejects a sample, the transaction is rolled back and Studio reports the error.

CSV and JSON imports have a separate preview and confirmation step. CSV files must include a header row; JSON files must contain an array of row objects. Imports are limited to 1 MiB and 500 rows, skip database-generated defaults when cells are blank, and reject unknown or binary columns. The import is atomic: a type, required-value, uniqueness, or other database constraint error rolls back the full batch. Existing rows are never replaced or deleted.

The browser and its write actions are available only in the development-only Studio module, behind the Studio login and CSRF protection. Tables without a supported primary key remain read-only. A pending import preview is stored in the signed-in developer's session for up to 10 minutes and is discarded after confirmation or expiry.
