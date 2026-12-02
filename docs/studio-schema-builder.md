# Zara Studio schema builder

Studio's schema builder can create tables, add columns, and edit supported
columns from the table list. Every change requires a SQL preview followed by a
separate confirmation; the confirmation is tied to the exact SQL and active
database connection.

When editing a column, Studio can change its name, type, length or decimal
precision/scale, nullability, and default. MySQL integer columns can also
toggle `UNSIGNED`. The default action can keep the existing value, set a new
literal value (including an empty string), or remove the default. PostgreSQL
preserves an existing default expression when the selected action is “Keep
existing”; new defaults are literals, not raw SQL expressions.

Primary-key and auto-increment columns cannot be edited. Existing indexes and
constraints are retained and cannot be changed through this form. SQLite's
native `ALTER TABLE` support limits edits to renaming a column; type,
nullability, and default changes are rejected rather than rebuilding the
table and risking dependent indexes, triggers, or foreign keys. Type changes
that are accepted by the form can still fail if existing data is incompatible;
the database error is reported and the preview must be confirmed again after
any change.

The schema builder also supports `enum` (one allowed value) and `set` (zero or
more allowed values), with one choice per line in the “Allowed values” field.
MySQL uses its native `ENUM` and `SET` types. PostgreSQL stores enums as
`VARCHAR` with a named `CHECK` constraint and sets as `JSONB` arrays with a
constraint limiting their members. SQLite stores enums as `TEXT` with a
`CHECK`, and sets as JSON text validated by insert/update triggers. Set labels
cannot contain commas, matching MySQL's native representation.

Studio reads the declared values back when rendering row forms; sets appear as
checkboxes. Changing enum/set choices on PostgreSQL or SQLite is rejected
because it requires rebuilding or replacing constraints; renaming the column
is supported. MySQL can alter the native choices, subject to the database's
usual data-conversion rules.
