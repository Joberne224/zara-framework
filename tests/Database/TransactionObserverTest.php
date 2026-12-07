<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Psr\Log\NullLogger;
use Zara\Database\Exceptions\TransactionException;
use Zara\Database\Instrumentation\TransactionEvent;
use Zara\Database\Instrumentation\TransactionObserverInterface;
use Zara\Database\Internal\Shared\TransactionManager;
use Zara\Database\SqliteDatabase;
use Zara\Database\SqliteConfig;

/**
 * Unit tests for the transactional observer instrumentation of
 * TransactionManager, plus scope installation through AbstractSqlDatabase.
 *
 * Engine: real SQLite (:memory: / temp file, the only server available in
 * this environment). Failures are produced by a PDO subclass overriding the
 * three transactional methods — they are not final — so the manager's real
 * failure paths (exception propagation, depth bookkeeping, event emission)
 * are exercised, not simulated by fakes.
 */

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $message);
    }
}

/** Collects every event, keyed by label. */
final class RecordingObserver implements TransactionObserverInterface
{
    /** @var list<TransactionEvent> */
    public array $events = [];

    public function record(TransactionEvent $event): void
    {
        $this->events[] = $event;
    }
}

final class ExplodingObserver implements TransactionObserverInterface
{
    public function record(TransactionEvent $event): void
    {
        throw new LogicException('observer must never break the transaction flow');
    }
}

/**
 * PDO whose transactional methods (and optionally exec) fail. exec can also
 * be made to fail selectively, to force SAVEPOINT / RELEASE / ROLLBACK TO
 * failures while ordinary statements keep working.
 */
final class FailingPdo extends PDO
{
    public function __construct(
        private readonly bool $failBegin = false,
        private readonly bool $failCommit = false,
        private readonly bool $failRollback = false,
        private readonly ?string $failExecContaining = null,
    ) {
        parent::__construct('sqlite::memory:');
    }

    public function beginTransaction(): bool
    {
        if ($this->failBegin) {
            throw new PDOException('driver refuses to start a transaction');
        }

        return parent::beginTransaction();
    }

    public function commit(): bool
    {
        if ($this->failCommit) {
            throw new PDOException('commit failed on the server');
        }

        return parent::commit();
    }

    public function rollBack(): bool
    {
        if ($this->failRollback) {
            throw new PDOException('rollback failed on the server');
        }

        return parent::rollBack();
    }

    public function exec(string $statement): int|false
    {
        if ($this->failExecContaining !== null && stripos($statement, $this->failExecContaining) !== false) {
            throw new PDOException('savepoint statement failed: ' . $statement);
        }

        return parent::exec($statement);
    }
}

// --- Shared helpers -----------------------------------------------------------

function collect(RecordingObserver $observer, callable $fn): TransactionEvent
{
    $before = count($observer->events);
    $fn();
    expect(count($observer->events) === $before + 1, 'exactly one event per operation');
    return $observer->events[$before];
}

function makeManager(PDO $pdo): TransactionManager
{
    return new TransactionManager(new NullLogger());
}

// --- 1. Begin physical: success -------------------------------------------------

$observer = new RecordingObserver();
$pdo = new PDO('sqlite::memory:');
$manager = makeManager($pdo);
$manager->setTransactionObserver($observer);
$event = collect($observer, fn () => $manager->begin($pdo));
expect($event->operation->name === 'BeginTransaction', 'begin success: operation is BeginTransaction');
expect($event->operation->nature() === 'physical', 'begin success: physical nature');
expect($event->succeeded, 'begin success: succeeded');
expect($event->transactionId === 1, 'begin success: first id is 1');
expect($event->depthBefore === 0 && $event->depthAfter === 1, 'begin success: depth 0 -> 1');
expect($event->durationMs >= 0, 'begin success: duration measured');
expect($event->savepointName === null, 'begin success: no savepoint name');
expect($manager->depth() === 1, 'begin success: manager depth is 1');

// --- 2. Begin physical: failure, null id, no identifier consumed -----------------

$failing = new FailingPdo(failBegin: true);
$observer = new RecordingObserver();
$manager = makeManager($failing);
$manager->setTransactionObserver($observer);
$event = null;
try {
    $manager->begin($failing);
    expect(false, 'begin failure: TransactionException must be thrown');
} catch (TransactionException $e) {
    expect(str_contains($e->getMessage(), 'refuses to start'), 'begin failure: original message preserved');
    expect(count($observer->events) === 1, 'begin failure: exactly one event');
    $event = $observer->events[0];
}
expect($event !== null && $event->operation->name === 'BeginTransaction', 'begin failure: BeginTransaction event');
expect($event->succeeded === false, 'begin failure: not succeeded');
expect($event->transactionId === null, 'begin failure: transactionId is null');
expect($event->depthBefore === 0 && $event->depthAfter === 0, 'begin failure: depth unchanged');
expect($event->durationMs >= 0, 'begin failure: failed attempt keeps its duration');
expect($event->errorMessage !== null && str_contains((string) $event->errorMessage, 'refuses to start'), 'begin failure: real driver message carried');

// The failed begin consumed no identifier: the next successful begin takes id 1.
$healthy = new PDO('sqlite::memory:');
$event = collect($observer, fn () => $manager->begin($healthy));
expect($event->transactionId === 1, 'begin failure consumed no identifier: next begin gets id 1');
$manager->rollback($healthy);

// --- 3. Savepoint create: success and failure ------------------------------------

$observer = new RecordingObserver();
$pdo = new PDO('sqlite::memory:');
$manager = makeManager($pdo);
$manager->setTransactionObserver($observer);
$manager->begin($pdo);
$event = collect($observer, function () use ($manager, $pdo): void {
    $manager->begin($pdo);
});
expect($event->operation->name === 'CreateSavepoint', 'savepoint create: CreateSavepoint event');
expect($event->operation->nature() === 'logical', 'savepoint create: logical nature');
expect($event->succeeded, 'savepoint create: succeeded');
expect($event->transactionId === 1, 'savepoint create: root transaction id');
expect($event->savepointName === 'zara_sp_1', 'savepoint create: savepoint name carried');
expect($event->depthBefore === 1 && $event->depthAfter === 2, 'savepoint create: depth 1 -> 2');

$failing = new FailingPdo(failExecContaining: 'SAVEPOINT z');
$observer = new RecordingObserver();
$manager = makeManager($failing);
$manager->setTransactionObserver($observer);
$manager->begin($failing);
try {
    $manager->begin($failing);
    expect(false, 'savepoint failure: TransactionException must be thrown');
} catch (TransactionException $e) {
    expect(count($observer->events) === 2, 'savepoint failure: two events (begin + failed savepoint)');
    $event = $observer->events[1];
}
expect($event->operation->name === 'CreateSavepoint' && !$event->succeeded, 'savepoint failure: failed CreateSavepoint');
expect($event->transactionId === 1, 'savepoint failure: root id kept');
expect($event->depthBefore === 1 && $event->depthAfter === 1, 'savepoint failure: depth unchanged');

// --- 4. Commit physical: success and failure, rollback after failed commit -------

$observer = new RecordingObserver();
$pdo = new PDO('sqlite::memory:');
$manager = makeManager($pdo);
$manager->setTransactionObserver($observer);
$manager->begin($healthy);
$event = collect($observer, fn () => $manager->commit($healthy));
expect($event->operation->name === 'Commit', 'commit success: Commit event');
expect($event->operation->nature() === 'physical', 'commit success: physical nature');
expect($event->succeeded, 'commit success: succeeded');
expect($event->transactionId === 1, 'commit success: transaction id');
expect($event->depthBefore === 1 && $event->depthAfter === 0, 'commit success: depth 1 -> 0');
expect($manager->depth() === 0, 'commit success: manager closed');

// A RELEASE SAVEPOINT must never be reported as a commit physical, and vice versa.
$failing = new FailingPdo(failCommit: true);
$observer = new RecordingObserver();
$manager = makeManager($failing);
$manager->setTransactionObserver($observer);
$manager->begin($failing);
try {
    $manager->commit($failing);
    expect(false, 'commit failure: TransactionException must be thrown');
} catch (TransactionException $e) {
    expect(count($observer->events) === 2, 'commit failure: two events');
    $event = $observer->events[1];
}
expect($event->operation->name === 'Commit' && !$event->succeeded, 'commit failure: failed Commit');
expect($event->transactionId === 1, 'commit failure: transaction still open, id retained');
expect($event->depthBefore === 1 && $event->depthAfter === 1, 'commit failure: depth unchanged (transaction still open)');
expect($event->errorMessage !== null && str_contains((string) $event->errorMessage, 'commit failed'), 'commit failure: driver message carried');

// Rollback after the failed commit carries the same transaction id.
$event = collect($observer, fn () => $manager->rollback($failing));
expect($event->operation->name === 'Rollback' && $event->succeeded, 'rollback after failed commit: succeeded');
expect($event->transactionId === 1, 'rollback after failed commit: same transaction id');
expect($manager->depth() === 0, 'rollback after failed commit: manager closed');

// --- 5. Rollback physical: success and failure ------------------------------------

$failing = new FailingPdo(failRollback: true);
$observer = new RecordingObserver();
$manager = makeManager($failing);
$manager->setTransactionObserver($observer);
$manager->begin($failing);
try {
    $manager->rollback($failing);
    expect(false, 'rollback failure: TransactionException must be thrown');
} catch (TransactionException $e) {
    $event = $observer->events[1];
}
expect($event->operation->name === 'Rollback' && !$event->succeeded, 'rollback failure: failed Rollback');
expect($event->transactionId === 1 && $event->depthAfter === 1, 'rollback failure: id kept, depth unchanged');

// --- 6. Nested savepoints: release and rollback-to, depth 3 ----------------------

$observer = new RecordingObserver();
$pdo = new PDO('sqlite::memory:');
$manager = makeManager($pdo);
$manager->setTransactionObserver($observer);
$manager->begin($pdo);   // depth 1, physical
$manager->begin($pdo);   // depth 2, savepoint sp_1
$manager->begin($pdo);   // depth 3, savepoint sp_2
expect(count($observer->events) === 3, 'nested: three begins observed');
$event = collect($observer, fn () => $manager->commit($pdo));   // release sp_2
expect($event->operation->name === 'ReleaseSavepoint', 'nested commit: ReleaseSavepoint, not Commit');
expect($event->operation->nature() === 'logical', 'nested commit: logical nature');
expect($event->savepointName === 'zara_sp_2', 'nested commit: correct savepoint');
expect($event->transactionId === 1, 'nested commit: root transaction id');
expect($event->depthBefore === 3 && $event->depthAfter === 2, 'nested commit: depth 3 -> 2');
$event = collect($observer, fn () => $manager->rollback($pdo)); // rollback to sp_1
expect($event->operation->name === 'RollbackToSavepoint', 'nested rollback: RollbackToSavepoint, not Rollback');
expect($event->operation->nature() === 'logical', 'nested rollback: logical nature');
expect($event->savepointName === 'zara_sp_1', 'nested rollback: correct savepoint');
expect($event->depthBefore === 2 && $event->depthAfter === 1, 'nested rollback: depth 2 -> 1');
$event = collect($observer, fn () => $manager->commit($pdo));   // physical commit
expect($event->operation->name === 'Commit' && $event->operation->nature() === 'physical', 'outermost commit stays physical');
expect($event->depthBefore === 1 && $event->depthAfter === 0, 'outermost commit: depth 1 -> 0');
expect(count($observer->events) === 6, 'nested scenario: exactly six events total');

// --- 7. Successive physical transactions in one observation -----------------------

$observer = new RecordingObserver();
$pdo = new PDO('sqlite::memory:');
$manager = makeManager($pdo);
$manager->setTransactionObserver($observer);
$manager->begin($pdo);
$manager->commit($pdo);
$manager->begin($pdo);
$manager->rollback($pdo);
expect(count($observer->events) === 4, 'successive transactions: four events');
expect($observer->events[0]->transactionId === 1 && $observer->events[1]->transactionId === 1, 'first transaction: id 1');
expect($observer->events[2]->transactionId === 2 && $observer->events[3]->transactionId === 2, 'second transaction: fresh id 2');
expect($observer->events[2]->operation->name === 'BeginTransaction', 'second transaction: new BeginTransaction event');

// --- 8. Adopted transaction: internal id, no synthetic begin event ----------------

$pdo = new PDO('sqlite::memory:');
$pdo->beginTransaction(); // transaction opened outside the manager's knowledge
$observer = new RecordingObserver();
$manager = makeManager($pdo);
$manager->setTransactionObserver($observer);
$manager->adoptOpenTransaction();
expect(count($observer->events) === 0, 'adoption emits no event (no fake measurement)');
$event = collect($observer, fn () => $manager->commit($pdo));
expect($event->operation->name === 'Commit' && $event->succeeded, 'adopted: commit observed');
expect($event->transactionId === 1, 'adopted: valid internal identifier assigned');
expect($event->depthBefore === 1 && $event->depthAfter === 0, 'adopted: depth 1 -> 0');

// --- 9. Adopted transaction followed by a nested begin ----------------------------

$pdo = new PDO('sqlite::memory:');
$pdo->beginTransaction();
$observer = new RecordingObserver();
$manager = makeManager($pdo);
$manager->setTransactionObserver($observer);
$manager->adoptOpenTransaction();
$manager->begin($pdo); // now a savepoint on top of the adopted transaction
$event = collect($observer, fn () => $manager->commit($pdo)); // releases the savepoint only
expect($event->operation->name === 'ReleaseSavepoint', 'adopted + nested begin: commit releases the savepoint');
expect($event->transactionId === 1, 'adopted + nested begin: savepoint belongs to the adopted root id');
expect($event->savepointName === 'zara_sp_1', 'adopted + nested begin: correct savepoint name');
expect($manager->depth() === 1, 'adopted + nested begin: outer transaction still open');
expect($pdo->inTransaction(), 'adopted + nested begin: physical transaction not committed');
$event = collect($observer, fn () => $manager->rollback($pdo));
expect($event->operation->name === 'Rollback' && $event->operation->nature() === 'physical', 'outer rollback stays physical');
expect(!$pdo->inTransaction(), 'outer rollback ends the physical transaction');

// --- 10. Scope: restoration after exception, nested scopes ------------------------

$database = new SqliteDatabase(
    new SqliteConfig('transaction_observer_scope.sqlite', rootDirectory: sys_get_temp_dir()),
    new NullLogger(),
    false,
);
$database->connect();

$first = new RecordingObserver();
$second = new RecordingObserver();
expect($database instanceof Zara\Database\Instrumentation\TransactionObserverAwareInterface, 'AbstractSqlDatabase implements TransactionObserverAwareInterface');

// Exception inside the scope: observer restored, exception untouched.
try {
    $database->withTransactionObserver($first, function () use ($database, $second): void {
        // nested scope sees the outer observer replaced, then restores it
        $database->withTransactionObserver($second, function (): void {
            throw new RuntimeException('work failed');
        });
        expect(false, 'inner exception must propagate through the nested scope');
    });
    expect(false, 'exception must propagate through the outer scope');
} catch (RuntimeException $e) {
    expect($e->getMessage() === 'work failed', 'original exception propagates unchanged');
}

// After both failed scopes, transactional behaviour is intact and no observer leaked:
// each scope restored its own previous observer, so the stack is empty again.
$database->transaction(function (): void {
    // empty transaction: begin + commit, recorded by nobody
});
expect(count($first->events) === 0, 'outer scope restored its previous (absent) observer');
expect(count($second->events) === 0, 'nested observer not leaked after its scope closed');

// A successful scope records the events of the work it covers, then uninstalls.
$database->withTransactionObserver($first, fn () => $database->transaction(function (): void {
    // begin + commit observed by $first
}));
expect(count($first->events) === 2, 'scope records the events of the work it covers');
$database->transaction(function (): void {
    // after the scope closed: nobody observes
});
expect(count($first->events) === 2, 'scope uninstalled after completion');

// --- 11. Absent observer: identical behaviour --------------------------------------

$pdo = new PDO('sqlite::memory:');
$manager = makeManager($pdo);
$manager->begin($pdo);
$manager->begin($pdo);
$manager->commit($pdo);
$manager->commit($pdo);
expect($manager->depth() === 0, 'no observer: normal nesting works');

// --- 12. Failing observer: database exception preserved, transaction correct -------

$observer = new ExplodingObserver();
$database = new SqliteDatabase(
    new SqliteConfig('transaction_observer_exploding.sqlite', rootDirectory: sys_get_temp_dir()),
    new NullLogger(),
    false,
);
$database->connect();
$database->execute('CREATE TABLE IF NOT EXISTS observer_probe (id INTEGER PRIMARY KEY, v TEXT)');
$result = $database->withTransactionObserver($observer, function () use ($database): string {
    $database->insert('observer_probe', ['v' => 'kept']);
    return 'done';
});
expect($result === 'done', 'exploding observer: work completes');
expect($database->fetchOne('SELECT v FROM observer_probe WHERE v = ?', ['kept']) !== null, 'exploding observer: commit really happened');

// A real failure must surface as the database exception, not the observer's.
try {
    $database->withTransactionObserver($observer, function () use ($database): void {
        $database->transaction(function () use ($database): void {
            $database->execute('INSERT INTO observer_probe (v) VALUES (\'rolled\')');
            $database->execute('INSERT INTO observer_probe (missing_column) VALUES (1)');
        });
    });
    expect(false, 'sql failure must throw');
} catch (Throwable $e) {
    expect(!$e instanceof LogicException, 'exploding observer never replaces the database exception');
}
expect($database->fetchOne('SELECT v FROM observer_probe WHERE v = ?', ['rolled']) === null, 'exploding observer: rollback really happened');

// --- Cleanup ------------------------------------------------------------------------

@unlink(sys_get_temp_dir() . '/transaction_observer_scope.sqlite');
@unlink(sys_get_temp_dir() . '/transaction_observer_exploding.sqlite');

echo "TRANSACTION_OBSERVER_TESTS_OK\n";
