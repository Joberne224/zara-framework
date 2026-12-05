<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Zara\Studio\Database\Console\StatementScopeValidator;
use Zara\Studio\Http\StudioQueryController;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $message);
    }
}

/**
 * Asserts a statement is allowed / refused by the validator for a given
 * driver, current database and catalogue.
 */
function check(
    StatementScopeValidator $v,
    bool $allowed,
    string $sql,
    string $driver,
    string $current,
    array $catalogue,
    string $label,
): void {
    $assessment = $v->analyze($sql, $driver, $current, $catalogue);
    $violates = $assessment->violatesScope();
    if ($allowed) {
        expect(!$violates, "$label: \"$sql\" must be allowed" . ($violates ? ' (reason: ' . $assessment->reason() . ')' : '') . '.');
    } else {
        expect($violates, "$label: \"$sql\" must be refused.");
        expect($assessment->reason() !== '', "$label: \"$sql\" refusal must carry a reason.");
    }
}

$validator = new StatementScopeValidator();

// ---------------------------------------------------------------------------
// MySQL — current database "project", live-server catalogue.
// ---------------------------------------------------------------------------
$mysqlDb = 'project';
$mysqlCatalogue = ['project', 'other_db', 'app2', 'information_schema', 'mysql', 'sys', 'performance_schema'];

// Allowed: ordinary statements inside the connected database.
$mysqlAllowed = [
    'SELECT * FROM users',
    'SELECT u.name, o.total FROM users u JOIN orders o ON o.user_id = u.id WHERE u.id = 1',
    'SELECT * FROM project.users',
    'SELECT * FROM `project`.`users`',
    'SELECT c.email FROM `project` . `customers` c',
    'WITH recent AS (SELECT * FROM orders WHERE total > 100) SELECT * FROM recent',
    'INSERT INTO logs (message) VALUES (\'hello\')',
    'UPDATE users SET name = \'x\' WHERE id = 1',
    'DELETE FROM users WHERE id = 1',
    // Metadata catalogues are readable from any connection.
    'SELECT * FROM information_schema.tables',
    'SELECT * FROM mysql.user',
    // Keywords and foreign references hidden in comments or strings.
    "SELECT * FROM users -- USE other_db\n",
    'SELECT * FROM users /* DROP DATABASE other_db */',
    "SELECT 'DROP DATABASE other_db' AS note",
    "SELECT 'USE other_db' AS note",
    "INSERT INTO logs (message) VALUES ('DROP DATABASE app2')",
    // Two-part reference where the first segment is an alias, not a database.
    'SELECT n.title FROM notes n',
    'SELECT o.user_id FROM orders o WHERE o.total > 10',
];
foreach ($mysqlAllowed as $sql) {
    check($validator, true, $sql, 'mysql', $mysqlDb, $mysqlCatalogue, 'mysql');
}

// Refused: scope switches and cross-database references.
$mysqlRefused = [
    'USE other_db',
    'USE mysql',
    'CREATE DATABASE shadow',
    'CREATE SCHEMA shadow',
    'DROP DATABASE app2',
    'ALTER DATABASE app2 CHARACTER SET utf8mb4',
    'SELECT * FROM other_db.users',
    'SELECT * FROM `other_db`.`users`',
    'SELECT * FROM other_db . users',
    'SELECT * FROM `other_db`.`users`.`email`',
    'SELECT other_db.fn()',
    'SELECT * FROM app2.orders o JOIN project.users u ON u.id = o.user_id',
    'INSERT INTO other_db.logs (message) VALUES (\'x\')',
    'DROP TABLE other_db.users',
];
foreach ($mysqlRefused as $sql) {
    check($validator, false, $sql, 'mysql', $mysqlDb, $mysqlCatalogue, 'mysql');
}

// Documented false positive: an alias named exactly like a real database.
check($validator, false, 'SELECT n.title FROM notes n', 'mysql', $mysqlDb, ['project', 'n'], 'mysql false-positive');
// Without such a database in the catalogue, the same statement is fine.
check($validator, true, 'SELECT n.title FROM notes n', 'mysql', $mysqlDb, ['project'], 'mysql false-positive');
// Degraded mode (catalogue unreadable): keyword rules still apply.
check($validator, false, 'USE other_db', 'mysql', $mysqlDb, [], 'mysql degraded');
check($validator, true, 'SELECT * FROM other_db.users', 'mysql', $mysqlDb, [], 'mysql degraded');

// ---------------------------------------------------------------------------
// PostgreSQL — current database "project".
// ---------------------------------------------------------------------------
$pgCatalogue = ['project', 'other_db', 'postgres', 'information_schema'];

$pgAllowed = [
    'SELECT * FROM users',
    'SELECT u.name FROM users u WHERE u.id = 1',
    'SELECT * FROM public.users',
    'SELECT * FROM "public"."users"',
    'WITH totals AS (SELECT sum(total) AS t FROM orders) SELECT * FROM totals',
    "INSERT INTO logs (message) VALUES ('hello')",
    "UPDATE users SET name = 'x' WHERE id = 1",
    'DELETE FROM users WHERE id = 1',
    'SELECT * FROM information_schema.tables',
    // Dollar-quoted string hiding forbidden keywords.
    'SELECT $tag$USE other_db$tag$ AS note',
    'SELECT $tag$DROP DATABASE other_db$tag$ AS note',
    "SELECT 'DROP DATABASE other_db' AS note",
    // Block comment hiding a foreign reference.
    'SELECT 1 /* other_db.users */',
    // Plain double quotes are identifiers in PostgreSQL, not strings.
    'SELECT "name" FROM users',
];
foreach ($pgAllowed as $sql) {
    check($validator, true, $sql, 'postgres', 'project', $pgCatalogue, 'postgres');
}

$pgRefused = [
    'CREATE DATABASE shadow',
    'DROP DATABASE other_db',
    'ALTER DATABASE other_db RENAME TO x',
    'CREATE SCHEMA shadow',
    'SELECT * FROM other_db.public.users',
    'SELECT * FROM other_db.users',
    'SELECT * FROM "other_db"."users"',
    'SELECT other_db.fn()',
    'INSERT INTO other_db.logs (message) VALUES (\'x\')',
];
foreach ($pgRefused as $sql) {
    check($validator, false, $sql, 'postgres', 'project', $pgCatalogue, 'postgres');
}

// ---------------------------------------------------------------------------
// SQLite — single file, no catalogue: keyword rules only.
// ---------------------------------------------------------------------------
$sqliteCatalogue = [];

$sqliteAllowed = [
    'SELECT * FROM users',
    'SELECT u.name FROM users u WHERE u.id = 1',
    'SELECT * FROM [users]',
    'SELECT * FROM "users"',
    'WITH recent AS (SELECT * FROM logs) SELECT * FROM recent',
    "INSERT INTO logs (message) VALUES ('ATTACH DATABASE x')",
    'UPDATE users SET name = \'x\' WHERE id = 1',
    'DELETE FROM users WHERE id = 1',
    '-- ATTACH DATABASE \'/tmp/other.sqlite\' AS aux\nSELECT 1',
    '/* USE mysql */ SELECT 1',
];
foreach ($sqliteAllowed as $sql) {
    check($validator, true, $sql, 'sqlite', '/tmp/app.sqlite', $sqliteCatalogue, 'sqlite');
}

$sqliteRefused = [
    "ATTACH DATABASE '/tmp/other.sqlite' AS aux",
    'ATTACH aux',
    'DETACH aux',
    'CREATE DATABASE shadow',
];
foreach ($sqliteRefused as $sql) {
    check($validator, false, $sql, 'sqlite', '/tmp/app.sqlite', $sqliteCatalogue, 'sqlite');
}

// ---------------------------------------------------------------------------
// Controller wiring: run() refuses the first out-of-scope statement of a
// batch, through the same private entry point the request path uses.
// ---------------------------------------------------------------------------
$controller = (new ReflectionClass(StudioQueryController::class))->newInstanceWithoutConstructor();
$scopeValidator = new ReflectionMethod(StudioQueryController::class, 'scopeValidator');
expect($scopeValidator->invoke($controller) instanceof StatementScopeValidator, 'The controller builds a scope validator without constructor changes.');

$scopeViolation = new ReflectionMethod(StudioQueryController::class, 'scopeViolation');

$catalogue = ['project', 'other_db'];
expect(
    $scopeViolation->invoke($controller, ['SELECT * FROM users'], 'mysql', 'project', $catalogue) === null,
    'A single in-scope SELECT must pass the controller gate.',
);
expect(
    $scopeViolation->invoke($controller, ['SELECT 1', 'UPDATE users SET name = \'x\' WHERE id = 1'], 'mysql', 'project', $catalogue) === null,
    'In-scope INSERT/UPDATE/DELETE statements must pass the controller gate.',
);
$violation = $scopeViolation->invoke($controller, ['SELECT 1', 'USE other_db'], 'mysql', 'project', $catalogue);
expect(is_string($violation) && $violation !== '', 'A multi-statement batch containing USE must be refused.');
$violation = $scopeViolation->invoke($controller, ['SELECT * FROM other_db.users'], 'mysql', 'project', $catalogue);
expect(is_string($violation) && str_contains($violation, 'other_db'), 'A cross-database SELECT must be refused and name the database.');
expect(
    $scopeViolation->invoke($controller, ['SELECT * FROM information_schema.tables'], 'mysql', 'project', $catalogue) === null,
    'A metadata catalogue query must stay allowed.',
);
expect(
    $scopeViolation->invoke($controller, ['ATTACH DATABASE \'x\' AS aux'], 'sqlite', '/tmp/app.sqlite', []) !== null,
    'ATTACH must be refused through the controller gate on SQLite.',
);

echo "STATEMENT_SCOPE_TESTS_OK\n";
