<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Psr\Http\Message\StreamInterface;
use Psr\Log\NullLogger;
use Zara\Core\Config\Env;
use Zara\Core\Files\Interfaces\FileCollectionInterface;
use Zara\Core\Http\HttpStatusCode;
use Zara\Core\Http\Internal\ArraySessionStorage;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\HeadersInterface;
use Zara\Core\Http\Interfaces\MethodInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\Interfaces\UriInterface;
use Zara\Core\Http\ParameterBag;
use Zara\Core\Http\Session;
use Zara\Core\Http\SessionConfig;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Core\Routing\Router;
use Zara\Database\AbstractSqlDatabase;
use Zara\Database\Admin\Driver\MysqlDatabaseAdminGateway;
use Zara\Database\DatabaseInterface;
use Zara\Database\Internal\ConnectionInterface;
use Zara\Database\Internal\IdentifierQuoterInterface;
use Zara\Database\Internal\Mysql\IdentifierQuoter;
use Zara\Database\Internal\PdoProviderInterface;
use Zara\Database\Internal\Shared\StatementCache;
use Zara\Database\Internal\Shared\TransactionManager;
use Zara\Database\Internal\StatementExecutorInterface;
use Zara\Database\MysqlDatabase;
use Zara\Database\Schema\Blueprint;
use Zara\Database\Schema\Exception\SchemaException;
use Zara\Database\Schema\Grammar\Mysql\MysqlGrammar;
use Zara\Database\Schema\Grammar\Postgres\PostgresGrammar;
use Zara\Database\Schema\Grammar\Sqlite\SqliteGrammar;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\Studio\Http\StudioCredential;
use Zara\Studio\Http\StudioGate;
use Zara\Studio\Http\StudioSchemaController;
use Zara\View\Interfaces\ViewInterface;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class TableOptionsStatement extends PDOStatement
{
    /** @param list<array<string, mixed>> $rows */
    public function __construct(private array $rows)
    {
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array|false
    {
        return $this->rows;
    }

    public function rowCount(): int
    {
        return 1;
    }
}

final class TableOptionsExecutor implements StatementExecutorInterface
{
    /** @var list<string> */
    public array $queries = [];

    public function execute(string $query, array $params): PDOStatement
    {
        $this->queries[] = $query;

        return new TableOptionsStatement(match ($query) {
            'SHOW ENGINES' => [
                ['Engine' => 'InnoDB', 'Support' => 'DEFAULT'],
                ['Engine' => 'MyISAM', 'Support' => 'YES'],
                ['Engine' => 'Unavailable', 'Support' => 'NO'],
            ],
            'SHOW COLLATION' => [
                ['Collation' => 'utf8mb4_unicode_ci', 'Charset' => 'utf8mb4', 'Default' => 'Yes'],
                ['Collation' => 'utf8mb4_bin', 'Charset' => 'utf8mb4', 'Default' => null],
            ],
            default => [],
        });
    }
}

final class TableOptionsConnection implements ConnectionInterface, PdoProviderInterface
{
    public function connect(): void {}

    public function disconnect(): void {}

    public function isConnected(): bool
    {
        return true;
    }

    public function getPdo(): PDO
    {
        // StudioConnectionManager::reconcileConsoleTransaction() reads the
        // transaction state of every connection it hands out. Queries still
        // go through the executor above; this PDO only has to answer
        // inTransaction() (always false: no transaction is ever begun here).
        static $pdo = null;

        return $pdo ??= new PDO('sqlite::memory:');
    }

    public function getProfilerInfo(): array
    {
        return ['driver' => 'mysql', 'connected' => true];
    }
}

final class TableOptionsCsrf implements CsrfTokenManagerInterface
{
    public function getFieldName(): string { return 'csrf'; }

    public function getHeaderName(): string { return 'X-CSRF-Token'; }

    public function getToken(): string { return 'token'; }

    public function refresh(): string { return 'token'; }

    public function isValid(mixed $token): bool { return $token === 'token'; }

    public function field(): string { return '<input type="hidden">'; }
}

final class TableOptionsRequest implements RequestInterface
{
    public function __construct(private array $post) {}

    public function withUri(UriInterface $uri): static { throw new LogicException(); }

    public function withHeaders(HeadersInterface $headers): static { throw new LogicException(); }

    public function withHeader(string $name, string|array $value): static { throw new LogicException(); }

    public function withBody(string|StreamInterface $body): static { throw new LogicException(); }

    public function withAttribute(string $name, mixed $value): static { throw new LogicException(); }

    public function getAttribute(string $name, mixed $default = null): mixed { throw new LogicException(); }

    public function getAttributes(): array { throw new LogicException(); }

    public function getQueryParams(): ParameterBag { return new ParameterBag(); }

    public function getPostParams(): ParameterBag { return new ParameterBag($this->post); }

    public function getServerParams(): ParameterBag { throw new LogicException(); }

    public function getCookie(): ParameterBag { throw new LogicException(); }

    public function getMethod(): MethodInterface { throw new LogicException(); }

    public function getBasePath(): string { return ''; }

    public function getUri(): UriInterface { throw new LogicException(); }

    public function getHeaders(): HeadersInterface { throw new LogicException(); }

    public function getBody(): StreamInterface { throw new LogicException(); }

    public function getFiles(): FileCollectionInterface { throw new LogicException(); }
}

final class TableOptionsRenderStopped extends RuntimeException
{
}

final class TableOptionsView implements ViewInterface
{
    /** @var array<string, mixed> */
    public array $data = [];

    public function render(
        string $template,
        array $data = [],
        int $statusCode = HttpStatusCode::OK,
    ): ResponseInterface {
        $this->data = $data;

        throw new TableOptionsRenderStopped();
    }
}

function mysqlDatabase(TableOptionsExecutor $executor): MysqlDatabase
{
    $database = (new ReflectionClass(MysqlDatabase::class))->newInstanceWithoutConstructor();
    $properties = [
        'connections' => new TableOptionsConnection(),
        'statements' => new StatementCache(),
        'transactions' => new TransactionManager(),
        'executor' => $executor,
        'identifiers' => new IdentifierQuoter(new NullLogger()),
        'logger' => new NullLogger(),
        'logQueries' => false,
    ];
    foreach ($properties as $name => $value) {
        (new ReflectionProperty(AbstractSqlDatabase::class, $name))->setValue($database, $value);
    }

    return $database;
}

function tableOptionsController(
    SessionInterface $session,
    DatabaseInterface $database,
    RouterInterface $router,
    TableOptionsView $view,
): StudioSchemaController {
    $credential = (new ReflectionClass(StudioCredential::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(StudioCredential::class, 'accounts'))->setValue($credential, [
        'test-user' => ['password_hash' => 'unused', 'permissions' => ['database.structure']],
    ]);

    $gate = (new ReflectionClass(StudioGate::class))->newInstanceWithoutConstructor();
    foreach (['credential' => $credential, 'session' => $session, 'router' => $router] as $name => $value) {
        (new ReflectionProperty(StudioGate::class, $name))->setValue($gate, $value);
    }

    $connections = new StudioConnectionManager($session, new NullLogger(), sys_get_temp_dir());
    $profile = [
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => '3306',
        'database' => 'test_db',
        'username' => 'test_user',
        'password' => '',
        'ssl_ca' => '',
    ];
    $session->set('studio.database_connection', $profile);
    (new ReflectionProperty(StudioConnectionManager::class, 'database'))->setValue($connections, $database);
    $key = new ReflectionMethod(StudioConnectionManager::class, 'key');
    (new ReflectionProperty(StudioConnectionManager::class, 'connectionKey'))->setValue(
        $connections,
        $key->invoke($connections, $profile),
    );

    return new StudioSchemaController(
        $gate,
        $connections,
        new TableOptionsCsrf(),
        $session,
        $router,
        $view,
    );
}

$grammar = new MysqlGrammar();
$blueprint = static function (?string $engine = null, ?string $collation = null): Blueprint {
    $table = new Blueprint('items');
    if ($engine !== null) {
        $table->engine($engine);
    }
    if ($collation !== null) {
        $table->collation($collation);
    }
    $table->id();

    return $table;
};
$defaultSql = $grammar->compileCreate($blueprint())[0];
expect(!str_contains($defaultSql, ' ENGINE=') && !str_contains($defaultSql, ' CHARACTER SET '), 'Default MySQL SQL changed.');
expect(str_ends_with($grammar->compileCreate($blueprint('InnoDB'))[0], ' ENGINE=InnoDB'), 'ENGINE-only SQL is incorrect.');
expect(
    str_ends_with($grammar->compileCreate($blueprint(null, 'utf8mb4_unicode_ci'))[0], ' DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'),
    'COLLATE-only SQL is incorrect.',
);
expect(
    str_ends_with($grammar->compileCreate($blueprint('InnoDB', 'utf8mb4_bin'))[0], ' ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'),
    'Combined MySQL table options are incorrect.',
);
foreach ([$blueprint('InnoDB;DROP'), $blueprint(null, "utf8mb4_ci\n")] as $invalidBlueprint) {
    try {
        $grammar->compileCreate($invalidBlueprint);
        throw new RuntimeException('An invalid MySQL table option was accepted.');
    } catch (SchemaException) {
    }
}

$postgresSql = (new PostgresGrammar())->compileCreate($blueprint('InnoDB', 'utf8mb4_bin'))[0];
$sqliteSql = (new SqliteGrammar())->compileCreate($blueprint('InnoDB', 'utf8mb4_bin'))[0];
expect(!str_contains($postgresSql, 'ENGINE=') && !str_contains($postgresSql, 'COLLATE'), 'PostgreSQL emitted MySQL options.');
expect(!str_contains($sqliteSql, 'ENGINE=') && !str_contains($sqliteSql, 'COLLATE'), 'SQLite emitted MySQL options.');

$executor = new TableOptionsExecutor();
$database = mysqlDatabase($executor);
$gateway = new MysqlDatabaseAdminGateway($database);
expect($gateway->engines() === [
    ['name' => 'InnoDB', 'default' => true],
    ['name' => 'MyISAM', 'default' => false],
], 'MySQL engine metadata filtering is incorrect.');
expect($gateway->collations() === [
    ['name' => 'utf8mb4_unicode_ci', 'charset' => 'utf8mb4', 'default' => true],
    ['name' => 'utf8mb4_bin', 'charset' => 'utf8mb4', 'default' => false],
], 'MySQL collation metadata is incorrect.');
$gateway->createDatabase('selected_db', 'utf8mb4_bin');
expect(str_ends_with(end($executor->queries), 'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'), 'Selected database collation was not applied.');
$gateway->createDatabase('default_db');
expect(str_ends_with(end($executor->queries), 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'), 'Default database collation changed.');
try {
    $gateway->createDatabase('invalid_db', 'utf8mb4_not_supported');
    throw new RuntimeException('An unsupported server collation was accepted.');
} catch (InvalidArgumentException) {
}

Env::init(true, 'development');
$storage = new ArraySessionStorage();
$session = new Session(new SessionConfig(), $storage);
$session->start();
$session->set(StudioGate::SESSION_KEY, 'test-user');
$router = new Router();
foreach ([
    ['GET', '/studio', 'studio.index'],
    ['GET', '/studio/connections', 'studio.connections'],
    ['GET', '/studio/databases', 'studio.database_admin.index'],
    ['GET', '/studio/databases/create', 'studio.database_admin.create_form'],
    ['GET', '/studio/commands', 'studio.commands'],
    ['GET', '/studio/queries', 'studio.queries'],
    ['POST', '/studio/logout', 'studio.logout'],
    ['POST', '/studio/schema/tables/create', 'studio.schema.create'],
] as [$method, $path, $name]) {
    $router->{$method === 'GET' ? 'get' : 'post'}($path, static fn () => null)->name($name);
}
$view = new TableOptionsView();
$controller = tableOptionsController($session, $database, $router, $view);
try {
    $controller->createTableForm();
    throw new RuntimeException('The initial create-table form did not render.');
} catch (TableOptionsRenderStopped) {
}
expect(
    $view->data['unavailableTableEngine'] === '' && $view->data['unavailableTableCollation'] === '',
    'The initial create-table form does not initialize unavailable option values.',
);
$post = static fn (string $intent, string $engine, string $collation, string $fingerprint = ''): TableOptionsRequest => new TableOptionsRequest([
    'csrf' => 'token',
    'table' => 'new_items',
    'intent' => $intent,
    'engine' => $engine,
    'collation' => $collation,
    'previewFingerprint' => $fingerprint,
    'columns' => [['name' => 'label', 'type' => 'string']],
]);

try {
    $controller->createTable($post('preview', 'UnknownEngine', ''));
    throw new RuntimeException('Studio accepted an engine outside its server whitelist.');
} catch (TableOptionsRenderStopped) {
}
expect(str_contains((string) $view->data['formError'], 'storage engine'), 'Studio did not reject an unlisted engine.');
expect($view->data['selectedTableEngine'] === 'UnknownEngine', 'Studio did not preserve the rejected engine selection.');

try {
    $controller->createTable($post('preview', '', 'utf8mb4_unknown'));
    throw new RuntimeException('Studio accepted a collation outside its server whitelist.');
} catch (TableOptionsRenderStopped) {
}
expect(str_contains((string) $view->data['formError'], 'collation'), 'Studio did not reject an unlisted collation.');
expect($view->data['selectedTableCollation'] === 'utf8mb4_unknown', 'Studio did not preserve the rejected collation selection.');

try {
    $controller->createTable($post('preview', 'InnoDB', 'utf8mb4_bin'));
    throw new RuntimeException('The SQL preview did not render.');
} catch (TableOptionsRenderStopped) {
}
$firstFingerprint = (string) $view->data['previewFingerprint'];
$previewSql = implode("\n", $view->data['previewSql']);
expect(str_contains($previewSql, 'ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'), 'Preview SQL omitted the selected table options.');

try {
    $controller->createTable($post('create', 'InnoDB', 'utf8mb4_unicode_ci', $firstFingerprint));
    throw new RuntimeException('A confirmation for a different preview was accepted.');
} catch (TableOptionsRenderStopped) {
}
$confirmedFingerprint = (string) $view->data['previewFingerprint'];
expect($confirmedFingerprint !== $firstFingerprint, 'The preview fingerprint did not change with collation.');
expect(str_contains((string) $view->data['formError'], 'preview expired'), 'A changed preview was not required to be confirmed again.');
expect(!array_filter($executor->queries, static fn (string $query): bool => str_starts_with($query, 'CREATE TABLE')), 'A changed preview created a table.');

$controller->createTable($post('create', 'InnoDB', 'utf8mb4_unicode_ci', $confirmedFingerprint));
$createQueries = array_values(array_filter(
    $executor->queries,
    static fn (string $query): bool => str_starts_with($query, 'CREATE TABLE'),
));
expect(count($createQueries) === 1, 'The confirmed table was not created exactly once.');
expect(
    str_ends_with($createQueries[0], 'ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'),
    'The confirmed table options differ from the accepted preview.',
);

echo "Schema table-option tests passed.\n";
