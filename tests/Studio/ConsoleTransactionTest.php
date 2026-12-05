<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Database\DatabaseInterface;
use Zara\Database\SqliteDatabase;
use Zara\Database\SqliteConfig;
use Zara\Studio\Database\Console\ConsoleQueryExecutor;
use Zara\Studio\Database\StudioConnectionManager;

/**
 * Real integration tests for the Studio console transaction lifecycle (P0.1).
 *
 * Engine: SQLite (the only server available in this environment — MySQL and
 * PostgreSQL servers are not running here; see the report). The persistence
 * mechanism under test (PDO::ATTR_PERSISTENT) and the transaction adoption
 * logic are engine-agnostic PDO behavior.
 *
 * A "request" is simulated the way the single-process dev server experiences
 * it: a fresh DatabaseInterface / StudioConnectionManager instance connecting
 * to the same persistent PDO.
 */

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $message);
    }
}

/** @return array<string, mixed> */
function record(string $label): array
{
    return [$label, [$label]];
}

final class ArraySession implements SessionInterface
{
    /** @param array<string, mixed> $data */
    public function __construct(private array $data = [], private readonly string $id = 'test-session')
    {
    }

    public function start(): void {}
    public function set(string $key, mixed $value): void { $this->data[$key] = $value; }
    public function get(string $key, mixed $default = null): mixed { return $this->data[$key] ?? $default; }
    public function has(string $key): bool { return array_key_exists($key, $this->data); }
    public function remove(string $key): void { unset($this->data[$key]); }
    public function pull(string $key, mixed $default = null): mixed { $v = $this->data[$key] ?? $default; unset($this->data[$key]); return $v; }
    public function all(): array { return $this->data; }
    public function clear(): void { $this->data = []; }
    public function destroy(): void { $this->data = []; }
    public function regenerate(): void {}
    public function save(): void {}
    public function getId(): string { return $this->id; }
    public function setFlash(string $key, mixed $value): void { $this->data['__flash'][$key] = $value; }
    public function getFlash(string $key, mixed $default = null): mixed { $v = $this->data['__flash'][$key] ?? $default; unset($this->data['__flash'][$key]); return $v; }
    public function hasFlash(string $key): bool { return isset($this->data['__flash'][$key]); }
    public function isStarted(): bool { return true; }
}

function makeDatabase(string $sqlitePath): SqliteDatabase
{
    $database = new SqliteDatabase(
        new SqliteConfig(basename($sqlitePath), options: [\PDO::ATTR_PERSISTENT => true], rootDirectory: dirname($sqlitePath)),
        new NullLogger(),
        false,
    );
    $database->connect();

    return $database;
}

function makeManager(string $sqlitePath, ArraySession $session): StudioConnectionManager
{
    return new StudioConnectionManager(
        $session,
        new NullLogger(),
        dirname($sqlitePath),
    );
}

function countRows(DatabaseInterface $db, string $v): int
{
    return (int) $db->fetchColumn('SELECT COUNT(*) FROM zara_txn_test WHERE v = ?', [$v]);
}

function executor(DatabaseInterface $db): ConsoleQueryExecutor
{
    return new ConsoleQueryExecutor($db);
}

// --- Setup -----------------------------------------------------------------

$sqlitePath = tempnam(sys_get_temp_dir(), 'studio_txn_test_');
unlink($sqlitePath);
$sqlitePath .= '.sqlite';
$cleanup = static function () use ($sqlitePath): void {
    foreach ([$sqlitePath, $sqlitePath . '-wal', $sqlitePath . '-shm', $sqlitePath . '-journal'] as $f) {
        if (is_file($f)) { @unlink($f); }
    }
};
$cleanup();

$dbA = makeDatabase($sqlitePath);
$dbA->execute('CREATE TABLE zara_txn_test (id INTEGER PRIMARY KEY AUTOINCREMENT, v TEXT NOT NULL)');
$dbA->execute("INSERT INTO zara_txn_test (v) VALUES ('baseline')");

// --- T5: the physical connection persists across simulated requests --------
$dbB = makeDatabase($sqlitePath);
expect($dbB !== $dbA, 'T5: two instances must be distinct objects');
expect($dbA->isInTransaction() === false, 'T5: no transaction before BEGIN');

$dbA->beginTransaction();
expect($dbB->isInTransaction() === true, 'T5: instance B must see the transaction opened by instance A (same persistent connection)');

// --- T6: badge state before / during / after -------------------------------
$execA = executor($dbA);
$execB = executor($dbB);
expect($execB->isInTransaction() === true, 'T6: badge (executor on fresh instance) is true during the transaction');

// --- T1: BEGIN -> SELECT -> COMMIT -----------------------------------------
$selectResult = $execB->execute('SELECT v FROM zara_txn_test ORDER BY id');
expect($selectResult->success, 'T1: SELECT inside the transaction succeeds');
expect($selectResult->inTransaction === true, 'T1: result reports the transaction state');
$insertResult = $execB->execute("INSERT INTO zara_txn_test (v) VALUES ('committed-row')");
expect($insertResult->success && $insertResult->affectedRows === 1, 'T1: INSERT inside the transaction affects 1 row');
expect($execB->commit(), 'T1: COMMIT succeeds on the connection opened by another instance');
expect($execB->isInTransaction() === false, 'T6: badge false after COMMIT');

$verifier = makeDatabase($sqlitePath);
expect(countRows($verifier, 'committed-row') === 1, 'T1: committed row is persisted for an independent connection');
$verifier->disconnect();

// --- T2: BEGIN -> INSERT -> ROLLBACK ---------------------------------------
expect($execA->beginTransaction(), 'T2: BEGIN succeeds');
expect($execA->execute("INSERT INTO zara_txn_test (v) VALUES ('rolled-back-row')")->affectedRows === 1, 'T2: INSERT inside the transaction affects 1 row');
expect(countRows($dbA, 'rolled-back-row') === 1, 'T2: row visible inside the transaction');
expect($execA->rollback(), 'T2: ROLLBACK succeeds');
expect(countRows($dbA, 'rolled-back-row') === 0, 'T2: rolled-back row is gone');
expect($execA->isInTransaction() === false, 'T6: badge false after ROLLBACK');

// --- T3: invalid SQL inside a transaction, recovery stays coherent ---------
expect($execA->beginTransaction(), 'T3: BEGIN succeeds');
$bad = $execA->execute('SELEC nope FROM zara_txn_test');
expect($bad->success === false && $bad->error !== '', 'T3: invalid SQL reports a failure without throwing');
expect($execA->isInTransaction() === true, 'T3: transaction still open after a failed statement');
expect($execA->execute("INSERT INTO zara_txn_test (v) VALUES ('after-error')")->affectedRows === 1, 'T3: transaction still usable after the failed statement');
expect($execA->rollback(), 'T3: ROLLBACK closes the transaction cleanly');
expect(countRows($dbA, 'after-error') === 0, 'T3: nothing from the failed-transaction session persisted');

// --- T4: several statements in one transaction ------------------------------
expect($execA->beginTransaction(), 'T4: BEGIN succeeds');
$execA->execute("INSERT INTO zara_txn_test (v) VALUES ('multi-1')");
$execA->execute("INSERT INTO zara_txn_test (v) VALUES ('multi-2')");
$execA->execute("UPDATE zara_txn_test SET v = 'multi-1-updated' WHERE v = 'multi-1'");
expect($execA->commit(), 'T4: COMMIT succeeds');
expect(countRows($dbA, 'multi-1-updated') === 1 && countRows($dbA, 'multi-2') === 1, 'T4: all statements of the transaction persisted together');

// --- M: StudioConnectionManager lifecycle ----------------------------------

// M1: a transaction begun through the manager is adopted by the next
// "request" (fresh manager, same session) and can be committed there.
$session1 = new ArraySession();
$manager1 = makeManager($sqlitePath, $session1);
$manager1->connect(['driver' => 'sqlite', 'database' => basename($sqlitePath)]);
$mExec1 = executor($manager1->database());
expect($mExec1->beginTransaction(), 'M1: BEGIN through the manager succeeds');
$manager1->markConsoleTransactionOpen();
expect($mExec1->execute("INSERT INTO zara_txn_test (v) VALUES ('managed-row')")->affectedRows === 1, 'M1: INSERT inside the managed transaction');

// A new request does not call connect() again: it reads the profile back
// from the session, exactly like a fresh StudioConnectionManager would.
$session2 = new ArraySession([
    'studio.database_connection' => $session1->get('studio.database_connection'),
    'studio.database_connection.verified_at' => $session1->get('studio.database_connection.verified_at'),
    'studio.console.transaction_open' => true,
]);
$manager2 = makeManager($sqlitePath, $session2);
$mExec2 = executor($manager2->database());
expect($mExec2->isInTransaction(), 'M1: the next request sees the transaction (adopted, tracked by the session flag)');
expect($mExec2->commit(), 'M1: COMMIT from the second request succeeds');
expect(countRows($manager2->database(), 'managed-row') === 1, 'M1: managed transaction committed across requests');

// M2: an abandoned transaction (session flag lost) is rolled back on the
// next request, so locks never dangle on the pooled connection.
$session3 = new ArraySession();
$manager3 = makeManager($sqlitePath, $session3);
$manager3->connect(['driver' => 'sqlite', 'database' => basename($sqlitePath)]);
$mExec3 = executor($manager3->database());
expect($mExec3->beginTransaction(), 'M2: BEGIN succeeds');
$manager3->markConsoleTransactionOpen();
expect($mExec3->execute("INSERT INTO zara_txn_test (v) VALUES ('abandoned-row')")->affectedRows === 1, 'M2: INSERT inside the transaction that will be abandoned');

$session4 = new ArraySession([ // same session, but the transaction flag was lost
    'studio.database_connection' => $session3->get('studio.database_connection'),
    'studio.database_connection.verified_at' => $session3->get('studio.database_connection.verified_at'),
]);
$manager4 = makeManager($sqlitePath, $session4);
expect($manager4->database()->isInTransaction() === false, 'M2: the abandoned transaction was rolled back on the next request');
expect(countRows($manager4->database(), 'abandoned-row') === 0, 'M2: the abandoned work was not persisted');
expect($manager4->pullConsoleTransactionLost(), 'M2: the abandoned transaction raised a one-shot loss notice');
expect($manager4->pullConsoleTransactionLost() === false, 'M2: the loss notice is consumed on first read');

// M4: a transaction whose flag survived but whose transaction vanished
// (rolled back when its request ended — what PHP does to every request's
// PDO objects on the dev server) raises the same one-shot notice instead of
// silently dropping the user's transaction.
$session6 = new ArraySession([
    'studio.database_connection' => $session3->get('studio.database_connection'),
    'studio.database_connection.verified_at' => $session3->get('studio.database_connection.verified_at'),
    'studio.console.transaction_open' => true, // stale: no transaction exists anymore
]);
$manager6 = makeManager($sqlitePath, $session6);
expect($manager6->database()->isInTransaction() === false, 'M4: no transaction is open for the stale flag');
expect($manager6->pullConsoleTransactionLost(), 'M4: the lost transaction raised a one-shot notice');
expect($manager6->pullConsoleTransactionLost() === false, 'M4: the notice is consumed exactly once');

// M3: disconnect() closes a still-open transaction instead of stranding it.
$manager5 = makeManager($sqlitePath, $session3);
$manager5->connect(['driver' => 'sqlite', 'database' => basename($sqlitePath)]);
$mExec5 = executor($manager5->database());
expect($mExec5->beginTransaction(), 'M3: BEGIN succeeds');
$manager5->markConsoleTransactionOpen();
$mExec5->execute("INSERT INTO zara_txn_test (v) VALUES ('disconnect-row')");
$manager5->disconnect();
$afterDisconnect = makeDatabase($sqlitePath);
expect(countRows($afterDisconnect, 'disconnect-row') === 0, 'M3: the transaction was rolled back on disconnect, not committed');
$afterDisconnect->disconnect();

// --- Engine-agnostic unit check: adoption of an already-open transaction ---
$reflection = new ReflectionClass(\Zara\Database\Internal\Shared\TransactionManager::class);
$manager = $reflection->newInstance();
expect($manager->depth() === 0, 'U: fresh TransactionManager depth is 0');
$manager->adoptOpenTransaction();
expect($manager->depth() === 1, 'U: adoptOpenTransaction raises depth from 0 to 1');
$manager->adoptOpenTransaction();
expect($manager->depth() === 1, 'U: adopting twice does not double-count');

// --- Teardown ----------------------------------------------------------------
$dbA->disconnect();
$dbB->disconnect();
$cleanup();

echo "CONSOLE_TRANSACTION_ALL_CHECKS_OK\n";
