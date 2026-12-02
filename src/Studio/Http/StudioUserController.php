<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Database\DatabaseInterface;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\View\Interfaces\ViewInterface;

/** Read-only view of database server accounts and Studio's own permission catalog. */
final class StudioUserController
{
    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioConnectionManager $connections,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
    ) {
    }

    public function index(): ResponseInterface
    {
        $this->gate->assertPermission('database.users');
        $profile = $this->connections->displayProfile() ?? [];
        $accounts = [];
        $roles = [];
        $grants = [];
        $permissionRows = [];
        $allowedPermissions = $this->gate->permissions();
        foreach (StudioPermissionCatalog::ALL as $permission => $description) {
            $permissionRows[] = ['name' => $permission, 'description' => $description, 'enabled' => in_array($permission, $allowedPermissions, true)];
        }
        $databaseUser = '';
        $error = '';
        $flashSuccess = $this->session->getFlash('studio.users.success', '');
        $flashError = $this->session->getFlash('studio.users.error', '');
        if ($profile !== []) {
            try {
                $db = $this->connections->database();
                $driver = $profile['driver'] ?? '';
                if ($driver === 'mysql') {
                    $databaseUser = (string) $db->fetchColumn('SELECT CURRENT_USER()');
                    foreach ($db->query('SELECT User AS username, Host AS host FROM mysql.user ORDER BY User, Host') as $row) {
                        $accounts[] = ['name' => (string) ($row['username'] ?? ''), 'scope' => (string) ($row['host'] ?? ''), 'status' => 'Account'];
                    }
                    $grants = $db->query('SELECT GRANTEE AS grantee, TABLE_SCHEMA AS database_name, TABLE_NAME AS table_name, PRIVILEGE_TYPE AS privilege FROM information_schema.TABLE_PRIVILEGES ORDER BY GRANTEE, TABLE_SCHEMA, TABLE_NAME, PRIVILEGE_TYPE');
                    array_push($grants, ...$db->query("SELECT GRANTEE AS grantee, TABLE_SCHEMA AS database_name, '(database)' AS table_name, PRIVILEGE_TYPE AS privilege FROM information_schema.SCHEMA_PRIVILEGES ORDER BY GRANTEE, TABLE_SCHEMA, PRIVILEGE_TYPE"));
                    foreach ($this->mysqlRoleMemberships($db) as $row) {
                        $roles[] = ['role' => (string) ($row['role_name'] ?? ''), 'member' => (string) ($row['member_name'] ?? '')];
                    }
                } elseif ($driver === 'postgres') {
                    $databaseUser = (string) $db->fetchColumn('SELECT current_user');
                    foreach ($db->query('SELECT rolname, rolcanlogin, rolsuper, rolcreatedb, rolcreaterole FROM pg_roles ORDER BY rolname') as $row) {
                        $flags = [];
                        foreach (['rolsuper' => 'superuser', 'rolcreatedb' => 'createdb', 'rolcreaterole' => 'createrole'] as $field => $label) {
                            if (in_array($row[$field] ?? false, [true, 1, '1', 't', 'true'], true)) $flags[] = $label;
                        }
                        $canLogin = in_array($row['rolcanlogin'] ?? false, [true, 1, '1', 't', 'true'], true);
                        $accounts[] = ['name' => (string) ($row['rolname'] ?? ''), 'scope' => 'cluster', 'status' => ($canLogin ? 'Login enabled' : 'Role only') . ($flags === [] ? '' : ' · ' . implode(', ', $flags))];
                    }
                    foreach ($db->query('SELECT parent.rolname AS role_name, member.rolname AS member_name FROM pg_auth_members m JOIN pg_roles parent ON parent.oid = m.roleid JOIN pg_roles member ON member.oid = m.member ORDER BY member.rolname, parent.rolname') as $row) {
                        $roles[] = ['role' => (string) ($row['role_name'] ?? ''), 'member' => (string) ($row['member_name'] ?? '')];
                    }
                    $grants = $db->query("SELECT r.rolname AS grantee, d.datname AS database_name, '(database)' AS table_name, p.privilege FROM pg_roles r CROSS JOIN pg_database d CROSS JOIN LATERAL (VALUES ('CONNECT', has_database_privilege(r.rolname, d.oid, 'CONNECT')), ('CREATE', has_database_privilege(r.rolname, d.oid, 'CREATE')), ('TEMPORARY', has_database_privilege(r.rolname, d.oid, 'TEMPORARY'))) AS p(privilege, allowed) WHERE p.allowed ORDER BY r.rolname, d.datname, p.privilege");
                    array_push($grants, ...$db->query("SELECT r.rolname AS grantee, n.nspname AS database_name, n.nspname AS table_name, p.privilege FROM pg_roles r CROSS JOIN pg_namespace n CROSS JOIN LATERAL (VALUES ('USAGE', has_schema_privilege(r.rolname, n.oid, 'USAGE')), ('CREATE', has_schema_privilege(r.rolname, n.oid, 'CREATE'))) AS p(privilege, allowed) WHERE p.allowed AND n.nspname !~ '^pg_' AND n.nspname <> 'information_schema' ORDER BY r.rolname, n.nspname, p.privilege"));
                    array_push($grants, ...$db->query("SELECT grantee, table_schema AS database_name, table_name, privilege_type AS privilege FROM information_schema.role_table_grants WHERE table_schema NOT LIKE 'pg_%' AND table_schema <> 'information_schema' ORDER BY grantee, table_schema, table_name, privilege_type"));
                } else {
                    $databaseUser = 'SQLite does not provide database accounts or roles';
                }
            } catch (\Throwable $exception) {
                $error = 'The connected SQL account cannot inspect all server accounts or grants: ' . $exception->getMessage();
            }
        }

        return $this->view->render('studio/users', [
            'activePage' => 'users', 'pageTitle' => 'Users and permissions · Studio',
            'profile' => $profile, 'accounts' => $accounts, 'roles' => $roles, 'grants' => $grants,
            'databaseUser' => $databaseUser, 'error' => $error,
            'flashSuccess' => $flashSuccess, 'flashError' => $flashError,
            'canManageDatabaseUsers' => $profile !== [] && in_array($profile['driver'] ?? '', ['mysql', 'postgres'], true),
            'canManageStudioAdmins' => in_array('studio.accounts.manage', $this->gate->permissions(), true),
            'studioPermissions' => $permissionRows,
            'connectionUrl' => $this->router->route('studio.connections'),
            'indexUrl' => $this->router->route('studio.index'),
            'tablesUrl' => $this->router->route('studio.tables'),
            'connectionsUrl' => $this->router->route('studio.connections'),
            'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            'commandsUrl' => $this->router->route('studio.commands'),
            'queriesUrl' => $this->router->route('studio.queries'),
            'csrfToken' => $this->csrf->getToken(), 'csrfFieldName' => $this->csrf->getFieldName(),
            'activeConnection' => $profile, 'signedIn' => true, 'logoutUrl' => $this->router->route('studio.logout'),
        ])
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function createDatabaseUser(RequestInterface $request): ResponseInterface
    {
        $this->authorizePost($request);
        $post = $request->getPostParams();
        $driver = $this->activeDriver();
        $username = trim($post->getString('username'));
        $password = $post->getString('password');
        $host = trim($post->getString('host', '%'));
        if (!$this->validAccountName($username) || strlen($password) < 12 || strlen($password) > 256) {
            return $this->userRedirect(false, 'Use a valid account name and a password between 12 and 256 bytes.');
        }
        try {
            if ($driver === 'mysql') {
                if (!$this->validHost($host)) throw new \RuntimeException('The MySQL host is invalid.');
                $sql = "CREATE USER " . $this->mysqlAccount($username, $host) . " IDENTIFIED BY " . $this->sqlLiteral($password);
            } else {
                $sql = 'CREATE ROLE ' . $this->connections->database()->quoteIdentifier($username) . ' LOGIN PASSWORD ' . $this->sqlLiteral($password);
            }
            $this->connections->database()->execute($sql);
            return $this->userRedirect(true, 'Database account created.');
        } catch (\Throwable $exception) {
            return $this->userRedirect(false, $exception->getMessage());
        }
    }

    public function dropDatabaseUser(RequestInterface $request): ResponseInterface
    {
        $this->authorizePost($request);
        $post = $request->getPostParams();
        $driver = $this->activeDriver();
        $username = trim($post->getString('username'));
        $host = trim($post->getString('host'));
        if (!$this->validAccountName($username) || $post->getString('confirmation') !== 'DROP ' . $username) {
            return $this->userRedirect(false, 'Type DROP followed by the exact account name to confirm.');
        }
        try {
            if ($this->isCurrentDatabaseAccount($driver, $username, $host)) throw new \RuntimeException('Connect with another database account before dropping this account.');
            if ($driver === 'mysql') {
                if (!$this->validHost($host)) throw new \RuntimeException('The MySQL host is invalid.');
                $sql = 'DROP USER ' . $this->mysqlAccount($username, $host);
            } else {
                $sql = 'DROP ROLE ' . $this->connections->database()->quoteIdentifier($username);
            }
            $this->connections->database()->execute($sql);
            return $this->userRedirect(true, 'Database account dropped.');
        } catch (\Throwable $exception) {
            return $this->userRedirect(false, $exception->getMessage());
        }
    }

    public function changeDatabasePassword(RequestInterface $request): ResponseInterface
    {
        $this->authorizePost($request);
        $post = $request->getPostParams();
        $driver = $this->activeDriver();
        $username = trim($post->getString('username'));
        $host = trim($post->getString('host'));
        $password = $post->getString('password');
        if (!$this->validAccountName($username) || strlen($password) < 12 || strlen($password) > 256) return $this->userRedirect(false, 'Use a valid account name and a password between 12 and 256 bytes.');
        try {
            if ($this->isCurrentDatabaseAccount($driver, $username, $host)) throw new \RuntimeException('Change the active connection profile before changing this database account password.');
            if ($driver === 'mysql') {
                if (!$this->validHost($host)) throw new \RuntimeException('The MySQL host is invalid.');
                $sql = 'ALTER USER ' . $this->mysqlAccount($username, $host) . ' IDENTIFIED BY ' . $this->sqlLiteral($password);
            } else {
                $sql = 'ALTER ROLE ' . $this->connections->database()->quoteIdentifier($username) . ' PASSWORD ' . $this->sqlLiteral($password);
            }
            $this->connections->database()->execute($sql);
            return $this->userRedirect(true, 'Database account password changed.');
        } catch (\Throwable $exception) {
            return $this->userRedirect(false, $exception->getMessage());
        }
    }

    public function changeDatabaseGrants(RequestInterface $request): ResponseInterface
    {
        $this->authorizePost($request);
        $post = $request->getPostParams();
        $driver = $this->activeDriver();
        $username = trim($post->getString('username'));
        $host = trim($post->getString('host', '%'));
        $database = trim($post->getString('database'));
        $object = trim($post->getString('object'));
        $operation = $post->getString('operation') === 'revoke' ? 'REVOKE' : 'GRANT';
        $privileges = array_map('strtoupper', array_filter(array_map('trim', explode(',', $post->getString('privileges')))));
        if (!$this->validAccountName($username) || !$this->validObjectName($database) || $privileges === []) return $this->userRedirect(false, 'Choose a valid account, database or schema, and at least one privilege.');
        try {
            if ($driver === 'mysql') {
                if (!$this->validHost($host) || ($object !== '' && !$this->validObjectName($object))) throw new \RuntimeException('The MySQL account host or table name is invalid.');
                $allowed = ['SELECT','INSERT','UPDATE','DELETE','CREATE','ALTER','INDEX','DROP','REFERENCES','EXECUTE'];
                $scope = $this->connections->database()->quoteIdentifier($database) . '.' . ($object === '' ? '*' : $this->connections->database()->quoteIdentifier($object));
                $account = $this->mysqlAccount($username, $host);
                if ($operation === 'GRANT') {
                    $sql = 'GRANT ' . $this->privilegeList($privileges, $allowed) . ' ON ' . $scope . ' TO ' . $account;
                } else {
                    $sql = 'REVOKE ' . $this->privilegeList($privileges, $allowed) . ' ON ' . $scope . ' FROM ' . $account;
                }
            } else {
                $scopeType = in_array($post->getString('scope'), ['schema', 'table'], true) ? $post->getString('scope') : 'database';
                $target = $this->connections->database()->quoteIdentifier($database);
                if ($scopeType === 'database') {
                    $allowed = ['CONNECT','CREATE','TEMPORARY'];
                    $target = 'DATABASE ' . $target;
                } elseif ($scopeType === 'schema') {
                    $allowed = ['USAGE','CREATE'];
                    $target = 'SCHEMA ' . $target;
                } else {
                    $activeDatabase = (string) (($this->connections->profile()['database'] ?? ''));
                    if ($database !== $activeDatabase) throw new \RuntimeException('For PostgreSQL table grants, use the currently connected database name.');
                    $schema = trim($post->getString('schema', 'public'));
                    if (!$this->validObjectName($schema) || !$this->validObjectName($object)) throw new \RuntimeException('Choose a valid schema and table.');
                    $allowed = ['SELECT','INSERT','UPDATE','DELETE','TRUNCATE','REFERENCES','TRIGGER'];
                    $target = 'TABLE ' . $this->connections->database()->quoteIdentifier($schema) . '.' . $this->connections->database()->quoteIdentifier($object);
                }
                $sql = $operation . ' ' . $this->privilegeList($privileges, $allowed) . ' ON ' . $target . ' ' . ($operation === 'GRANT' ? 'TO ' : 'FROM ') . $this->connections->database()->quoteIdentifier($username);
            }
            $this->connections->database()->execute($sql);
            return $this->userRedirect(true, 'Database privileges updated.');
        } catch (\Throwable $exception) {
            return $this->userRedirect(false, $exception->getMessage());
        }
    }

    private function authorizePost(RequestInterface $request): void
    {
        $this->gate->assertPermission('database.users');
        if (!in_array($this->activeDriver(), ['mysql', 'postgres'], true)) throw new ForbiddenException('SQLite does not support database accounts.');
        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) throw new ForbiddenException('Invalid or missing CSRF token.');
    }

    private function activeDriver(): string
    {
        $profile = $this->connections->profile();
        if ($profile === null) throw new ForbiddenException('Connect to a database first.');
        return $profile['driver'] ?? '';
    }

    private function userRedirect(bool $success, string $message): ResponseInterface
    {
        $this->session->setFlash($success ? 'studio.users.success' : 'studio.users.error', $message);
        return new \Zara\Core\Http\RedirectResponse($this->router->route('studio.users'));
    }

    private function validAccountName(string $value): bool { return $value !== '' && strlen($value) <= 63 && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1; }
    private function validObjectName(string $value): bool { return $value !== '' && strlen($value) <= 64 && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1; }
    private function validHost(string $value): bool { return $value !== '' && strlen($value) <= 255 && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1; }

    private function mysqlAccount(string $username, string $host): string
    {
        return $this->sqlLiteral($username) . '@' . $this->sqlLiteral($host);
    }

    /**
     * Role memberships use different system tables per MySQL-flavoured server:
     * MySQL 8 keeps them in mysql.role_edges, MariaDB in mysql.roles_mapping
     * (whose empty-User rows are role definitions, not memberships).
     */
    private function mysqlRoleMemberships(DatabaseInterface $db): array
    {
        if ($this->isMariaDb($db)) {
            return $db->query("SELECT Role AS role_name, CONCAT(User, '@', Host) AS member_name FROM mysql.roles_mapping WHERE User <> '' ORDER BY User, Role");
        }

        return $db->query('SELECT FROM_USER AS role_name, TO_USER AS member_name FROM mysql.role_edges ORDER BY TO_USER, FROM_USER');
    }

    private function isMariaDb(DatabaseInterface $db): bool
    {
        return str_contains(strtolower((string) $db->fetchColumn('SELECT VERSION()')), 'mariadb');
    }

    private function isCurrentDatabaseAccount(string $driver, string $username, string $host): bool
    {
        $current = (string) $this->connections->database()->fetchColumn($driver === 'mysql' ? 'SELECT CURRENT_USER()' : 'SELECT current_user');
        return $driver === 'mysql' ? $current === $username . '@' . $host : $current === $username;
    }

    private function sqlLiteral(string $value): string
    {
        $driver = $this->activeDriver();
        $literal = $driver === 'mysql'
            ? $this->connections->database()->fetchColumn('SELECT QUOTE(?)', [$value])
            : $this->connections->database()->fetchColumn('SELECT quote_literal(?)', [$value]);
        if (!is_string($literal) || $literal === '') throw new \RuntimeException('The database could not safely encode this account value.');
        return $literal;
    }

    /** @param list<string> $privileges @param list<string> $allowed */
    private function privilegeList(array $privileges, array $allowed): string
    {
        $selected = array_values(array_unique($privileges));
        if (array_diff($selected, $allowed) !== []) throw new \RuntimeException('One or more selected privileges are not valid for this scope.');
        return implode(', ', $selected);
    }
}
