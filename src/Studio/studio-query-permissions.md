# Studio SQL permissions

Studio's SQL workspace allows read statements by default. All other statement types require the explicit development permission below:

```dotenv
STUDIO_ALLOW_DESTRUCTIVE_SQL=true
```

Accepted truthy values are `1`, `true`, `yes`, and `on` (case-insensitive). The permission gates write SQL, including data changes and DDL; it does not replace the privileges of the database account connected to Studio. Keep the connected account limited to the operations needed for development.

The visual query builder only creates `SELECT` queries and does not use this permission.
