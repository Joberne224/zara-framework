<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Psr\Log\NullLogger;
use Zara\Database\SqliteDatabase;
use Zara\Database\SqliteConfig;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\Studio\Editing\SqlScriptImporter;
use Zara\Studio\Editing\TabularDataImporter;
use Zara\Studio\Exception\InvalidBrowseRequestException;
use Zara\Studio\Http\StudioImportController;
use Zara\Studio\Performance\ImportPerformanceReport;
use Zara\Studio\Performance\ImportPerformanceTracker;

/**
 * Real integration tests for the Studio import performance report.
 *
 * Engine: SQLite (the only server available in this environment — MySQL and
 * PostgreSQL servers are not running here; see the report). The measured
 * mechanisms (hrtime monotone clock, runtime memory readings, transaction
 * outcome observation) are engine-agnostic; only SQL dialects differ.
 *
 * Every metric asserted here was produced by a real import against a real
 * database. Nothing is simulated.
 */

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $message);
    }
}

final class ArraySessionForImport implements \Zara\Core\Http\Interfaces\SessionInterface
{
    /** @param array<string, mixed> $data */
    public function __construct(private array $data = [], private readonly string $id = 'test-import-session') {}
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

function makeImportDatabase(string $sqlitePath): SqliteDatabase
{
    $database = new SqliteDatabase(
        new SqliteConfig(basename($sqlitePath), options: [\PDO::ATTR_PERSISTENT => true], rootDirectory: dirname($sqlitePath)),
        new NullLogger(),
        false,
    );
    $database->connect();

    return $database;
}

function makeImportManager(string $sqlitePath): StudioConnectionManager
{
    $manager = new StudioConnectionManager(
        new ArraySessionForImport(),
        new NullLogger(),
        dirname($sqlitePath),
    );
    $manager->connect(['driver' => 'sqlite', 'database' => basename($sqlitePath)]);

    return $manager;
}

// --- Shared setup -------------------------------------------------------------

$sqlitePath = tempnam(sys_get_temp_dir(), 'studio_import_perf_');
unlink($sqlitePath);
$sqlitePath .= '.sqlite';
$cleanup = static function () use ($sqlitePath): void {
    foreach ([$sqlitePath, $sqlitePath . '-wal', $sqlitePath . '-shm', $sqlitePath . '-journal'] as $f) {
        if (is_file($f)) { @unlink($f); }
    }
};
$cleanup();

$manager = makeImportManager($sqlitePath);
$database = $manager->database();
$importer = $manager->tabularDataImporter();
$database->execute('CREATE TABLE imp_items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, score INTEGER NULL)');
$database->execute('CREATE TABLE imp_unique (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE)');

/** Run a tabular import the way the controller does (preview -> importTracked). */
function runImport(TabularDataImporter $importer, string $table, string $format, string $contents): array
{
    $performance = new ImportPerformanceTracker();
    $preview = $importer->preview($table, $format, $contents);
    $result = $importer->importTracked($table, $preview['rows'], false, $performance);

    return ['result' => $result, 'report' => $performance->report()];
}

function rowCount(Zara\Database\DatabaseInterface $db, string $table): int
{
    return (int) $db->fetchColumn("SELECT COUNT(*) FROM {$table}");
}

// --- F1..F4: successful imports in every tabular format -----------------------

$csv = runImport($importer, 'imp_items', 'csv', "name,score\nalpha,1\nbeta,2\ngamma,");
expect($csv['result']['count'] === 3, 'F1 (CSV): three rows imported');
expect($csv['report']->rowsRead === 3 && $csv['report']->rowsImported === 3, 'F1 (CSV): read/imported counts accurate');
expect($csv['report']->rowsIgnored === 0 && $csv['report']->rowsRejected === 0, 'F1 (CSV): no ignored or rejected rows');
expect($csv['report']->transactionState === 'committed', 'F1 (CSV): transaction state is committed');
expect($csv['report']->transactionCount === 1, 'F1 (CSV): exactly one transaction');
expect($csv['report']->totalDurationMs > 0, 'F1 (CSV): duration is a real positive measurement');
expect($csv['report']->peakMemoryBytes >= $csv['report']->startMemoryBytes && $csv['report']->peakMemoryBytes > 0, 'F1 (CSV): memory readings are real');
expect($csv['report']->throughput !== null && $csv['report']->throughput > 0 && $csv['report']->throughputUnit === 'rows/s', 'F1 (CSV): throughput computed from imported rows and real duration');
expect($csv['report']->commitDurationMs === null && $csv['report']->rollbackDurationMs === null, 'F1 (CSV): commit/rollback durations honestly absent (not instrumented)');
expect($csv['report']->recovery === null, 'F1 (CSV): no recovery note on a clean import');
expect($csv['report']->steps['normalize rows'] >= 0, 'F1 (CSV): normalize step measured');
expect(rowCount($database, 'imp_items') === 3, 'F1 (CSV): rows actually persisted');

$tsv = runImport($importer, 'imp_items', 'tsv', "name\tscore\ndelta\t4");
expect($tsv['result']['count'] === 1 && $tsv['report']->rowsImported === 1, 'F2 (TSV): one row imported');
expect($tsv['report']->transactionState === 'committed', 'F2 (TSV): committed');

$json = runImport($importer, 'imp_items', 'json', '[{"name":"epsilon","score":5},{"name":"zeta","score":null}]');
expect($json['result']['count'] === 2 && $json['report']->rowsImported === 2, 'F3 (JSON): two rows imported');
expect($json['report']->transactionState === 'committed', 'F3 (JSON): committed');

$jsonl = runImport($importer, 'imp_items', 'jsonl', "{\"name\":\"eta\",\"score\":6}\n\n{\"name\":\"theta\",\"score\":7}\n{\"name\":\"iota\",\"score\":8}");
expect($jsonl['result']['count'] === 3 && $jsonl['report']->rowsRead === 3, 'F4 (JSON Lines): three rows imported (blank line skipped by the existing parser)');
expect($jsonl['report']->transactionState === 'committed', 'F4 (JSON Lines): committed');

expect(rowCount($database, 'imp_items') === 9, 'F1-F4: all imports persisted (3+1+2+3)');

// --- F5: SQL script import ------------------------------------------------------

$sqlImporter = new SqlScriptImporter();
$performance = new ImportPerformanceTracker();
$statements = $sqlImporter->parse("INSERT INTO imp_items (name, score) VALUES ('kappa', 10);\nINSERT INTO imp_items (name, score) VALUES ('lambda', 11);\nSELECT COUNT(*) FROM imp_items;", 'sqlite');
$completed = 0;
$sqlResult = $sqlImporter->execute($database, $statements, $completed, $performance);
$sqlReport = $performance->report();
expect($sqlResult['statements'] === 3 && $sqlResult['affectedRows'] === 2 && $sqlResult['returnedRows'] === 1, 'F5 (SQL): 3 statements, 2 affected, 1 returned');
expect($sqlReport->statements === 3 && $sqlReport->affectedRows === 2 && $sqlReport->returnedRows === 1, 'F5 (SQL): report counts accurate');
expect($sqlReport->rowsRead === null, 'F5 (SQL): row counts are not fabricated for a script import');
expect($sqlReport->throughputUnit === 'statements/s', 'F5 (SQL): throughput reported in statements/s');
expect($sqlReport->transactionState === 'committed', 'F5 (SQL): committed');

// --- V1: validation error before the transaction -------------------------------

$performance = new ImportPerformanceTracker();
try {
    $importer->importTracked('imp_items', [['no_such_column' => 'x']], false, $performance);
    expect(false, 'V1: unknown column must throw');
} catch (InvalidBrowseRequestException) {
    $report = $performance->report();
    $performance->rejected(1);
    expect($report->transactionState === 'not-applicable', 'V1: state honestly not-applicable (no transaction started)');
    expect($report->transactionMode === 'none' && $report->transactionCount === null, 'V1: no transaction was used');
    expect($report->rowsImported === null, 'V1: nothing reported as imported');
}
expect(rowCount($database, 'imp_items') === 11, 'V1: no database change (9 tabular rows + 2 SQL rows)');

// --- V2: insertion error mid-transaction, real rollback -------------------------

$performance = new ImportPerformanceTracker();
try {
    $importer->importTracked('imp_unique', [['code' => 'A1'], ['code' => 'B2'], ['code' => 'A1']], false, $performance);
    expect(false, 'V2: duplicate unique code must throw');
} catch (\Throwable) {
    $performance->rejected(3);
    $report = $performance->report();
    expect($report->transactionState === 'rolled-back', 'V2: state is rolled-back after the real rollback');
    expect($report->recovery !== null && str_contains($report->recovery, 'rolled back'), 'V2: recovery note reflects a rollback that really happened');
    expect($report->rowsRead === 3 && $report->rowsImported === null, 'V2: rows read but none imported');
    expect($report->transactionCount === 1, 'V2: one transaction was used');
}
expect(rowCount($database, 'imp_unique') === 0, 'V2: rollback verified against the database — zero rows persisted');

// --- V3: failing SQL script, real rollback --------------------------------------

$performance = new ImportPerformanceTracker();
$statements = $sqlImporter->parse("INSERT INTO imp_unique (code) VALUES ('C1');\nINSERT INTO imp_unique (code) VALUES ('C1');\nINSERT INTO imp_unique (code) VALUES ('D4');", 'sqlite');
$completed = 0;
try {
    $sqlImporter->execute($database, $statements, $completed, $performance);
    expect(false, 'V3: duplicate code in script must throw');
} catch (\Throwable) {
    $report = $performance->report();
    expect($report->transactionState === 'rolled-back', 'V3: rolled back');
    expect($completed === 1, 'V3: completedStatements reports the statement that ran before the failure');
}
expect(rowCount($database, 'imp_unique') === 0, 'V3: the first INSERT did not survive the rollback');

// --- L1: large import at the row limit ------------------------------------------

$rows = [];
$csvLines = ["name,score"];
for ($i = 1; $i <= 500; $i++) {
    $csvLines[] = sprintf('bulk-%03d,%d', $i, $i);
    $rows[] = ['name' => sprintf('bulk-%03d', $i), 'score' => (string) $i];
}
$bulk = runImport($importer, 'imp_items', 'csv', implode("\n", $csvLines));
expect($bulk['result']['count'] === 500, 'L1: 500 rows (limit) imported');
expect($bulk['report']->rowsRead === 500 && $bulk['report']->rowsImported === 500, 'L1: counts accurate at the limit');
expect($bulk['report']->throughput > 0, 'L1: throughput measurable at the limit');
expect($bulk['report']->totalDurationMs > 0, 'L1: duration real');
unset($rows, $csvLines, $bulk);

// --- L2: over the limit keeps the existing behaviour -----------------------------

$csvLines = ["name,score"];
for ($i = 1; $i <= 501; $i++) { $csvLines[] = sprintf('over-%03d,%d', $i, $i); }
try {
    $importer->preview('imp_items', 'csv', implode("\n", $csvLines));
    expect(false, 'L2: over-limit import must throw');
} catch (InvalidBrowseRequestException) {
    expect(true, 'L2: over-limit throws as before');
}

// --- E1: empty file keeps the existing behaviour ---------------------------------

try {
    $importer->preview('imp_items', 'csv', '');
    expect(false, 'E1: empty file must throw');
} catch (InvalidBrowseRequestException) {
    expect(true, 'E1: empty file throws as before');
}

// --- M1: report serialization round-trip and legacy tolerance --------------------

$stored = $csv['report']->toArray();
$restored = ImportPerformanceReport::fromArray($stored);
expect($restored !== null, 'M1: fromArray restores a stored report');
expect($restored->rowsImported === 3 && $restored->transactionState === 'committed', 'M1: round-trip preserves the metrics');
expect(abs($restored->totalDurationMs - $csv['report']->totalDurationMs) < 1e-9, 'M1: duration survives the round-trip');
expect(ImportPerformanceReport::fromArray(['garbage']) === null, 'M1: legacy/garbage entries yield null instead of a fake report');
expect($restored->durationLabel() !== '', 'M1: duration label renders');
expect($restored->peakMemoryLabel() !== '', 'M1: memory label renders');
expect($restored->throughputLabel() !== null && str_contains((string) $restored->throughputLabel(), 'rows/s'), 'M1: throughput label renders');

// --- M2: zero-division guard on throughput ---------------------------------------

$tracker = new ImportPerformanceTracker();
$tracker->rows(0, 0);
$report = $tracker->report();
expect($report->throughput === null && $report->throughputUnit === null, 'M2: zero imported rows produce no throughput instead of a division by zero');
expect($report->throughputLabel() === null, 'M2: throughput label honestly absent');

// --- M3: session integration — report rides the import history --------------------
//
// The controller is built without its constructor (its other collaborators —
// gate, CSRF, router, view — are irrelevant here) and the real session and
// connection manager are injected reflectively, so the tested code path is
// the production one.

$session = new ArraySessionForImport();
$controller = (new ReflectionClass(StudioImportController::class))->newInstanceWithoutConstructor();
$inject = static function (string $property) use ($controller, $session, $manager): void {
    $prop = new ReflectionProperty(StudioImportController::class, $property);
    $prop->setAccessible(true);
    $prop->setValue($controller, $property === 'session' ? $session : $manager);
};
$inject('session');
$inject('connections');

$reflection = new ReflectionMethod(StudioImportController::class, 'recordImportHistory');
$reflection->setAccessible(true);
$reflection->invoke($controller, [
    'kind' => 'rows',
    'format' => 'csv',
    'source' => 'perf.csv',
    'table' => 'imp_items',
    'bytes' => 42,
    'records' => 3,
    'statements' => 0,
    'affectedRows' => 3,
    'status' => 'completed',
    'report' => $csv['report']->toArray(),
]);
$latest = $controller->latestImportReport('imp_items');
expect($latest !== null, 'M3: latestImportReport finds the stored report');
expect($latest['summary'] !== [] && $latest['transaction'] !== [], 'M3: view-shaped sections are populated');
expect($latest['summary'][0]['label'] === 'Total duration', 'M3: summary renders duration first');
$stateRow = null;
foreach ($latest['transaction'] as $row) {
    if ($row['label'] === 'Final state') { $stateRow = $row; }
}
expect($stateRow !== null && $stateRow['level'] === 'ok', 'M3: committed state maps to the ok badge');
expect($controller->latestImportReport('no_such_table') === null, 'M3: table without reports yields null');

// --- O: transaction observation (real SQLite, real imports) ---------------------
//
// The observer is installed exactly the way StudioImportController does it:
// through the TransactionObserverAwareInterface scope, around the production
// import calls. Durations come from the database layer's own TransactionManager
// instrumentation — nothing is simulated.

use Zara\Database\Instrumentation\TransactionObserverAwareInterface;
use Zara\Studio\Performance\ImportTransactionObserver;

expect($database instanceof TransactionObserverAwareInterface, 'O: the SQLite database supports transaction observation');

$performance = new ImportPerformanceTracker();
$preview = $importer->preview('imp_items', 'csv', "name,score\nobserved,1\ntwice,2");
$observedResult = $database->withTransactionObserver(
    new ImportTransactionObserver($performance),
    fn (): array => $importer->importTracked('imp_items', $preview['rows'], false, $performance),
);
$observedReport = $performance->report();
expect($observedResult['count'] === 2, 'O: observed import succeeds unchanged');
expect($observedReport->transactionState === 'committed', 'O: observed import committed');
expect($observedReport->commitDurationMs !== null && $observedReport->commitDurationMs >= 0, 'O: physical commit duration really measured');
expect($observedReport->physicalCommitCount === 1, 'O: exactly one physical commit');
expect($observedReport->physicalRollbackCount === null || $observedReport->physicalRollbackCount === 0, 'O: no physical rollback on a clean import (never attempted = never measured)');
expect($observedReport->failedCommitCount === 0 && ($observedReport->failedRollbackCount === null || $observedReport->failedRollbackCount === 0), 'O: no failed attempts on a clean import');
expect($observedReport->logicalCommitDurationMs === null && $observedReport->logicalCommitCount === null, 'O: no logical (savepoint) activity on a flat import — honestly absent');
expect(rowCount($database, 'imp_items') >= 11, 'O: observed import really persisted');

// The rendered report (as the controller builds it for browse.html) shows the
// real measured commit duration. History is recorded exactly the way the
// controller does after a successful import.
$recordHistory = new ReflectionMethod(StudioImportController::class, 'recordImportHistory');
$recordHistory->setAccessible(true);
$recordHistory->invoke($controller, [
    'kind' => 'rows',
    'format' => 'csv',
    'source' => 'observed.csv',
    'table' => 'imp_items',
    'bytes' => 24,
    'records' => 2,
    'statements' => 0,
    'affectedRows' => 2,
    'status' => 'completed',
    'tracked' => true,
    'report' => $observedReport->toArray(),
]);
$rendered = $controller->latestImportReport('imp_items');
expect($rendered !== null, 'O: latestImportReport still works after observed imports');
$hasMeasured = false;
foreach ($rendered['transaction'] as $row) {
    if ($row['label'] === 'Commit duration (physical)') {
        $hasMeasured = str_contains((string) $row['value'], 'ms');
    }
}
expect($hasMeasured, 'O: the rendered report shows the real measured commit duration');
$observedAt = rowCount($database, 'imp_items');

// Observed failure: the real rollback is measured, the database stays empty.
$performance = new ImportPerformanceTracker();
try {
    $database->withTransactionObserver(
        new ImportTransactionObserver($performance),
        fn (): array => $importer->importTracked('imp_unique', [['code' => 'OBS1'], ['code' => 'OBS1']], false, $performance),
    );
    expect(false, 'O: duplicate code must throw even under observation');
} catch (\Throwable) {
    $performance->rejected(2);
    $failedReport = $performance->report();
    expect($failedReport->transactionState === 'rolled-back', 'O: observed failure rolled back');
    expect($failedReport->rollbackDurationMs !== null && $failedReport->rollbackDurationMs >= 0, 'O: physical rollback duration really measured');
    expect($failedReport->physicalRollbackCount === 1, 'O: exactly one physical rollback');
    expect($failedReport->commitDurationMs === null, 'O: no commit was attempted, no commit duration invented');
    expect($failedReport->physicalCommitCount === null, 'O: no physical commit count on a rolled-back import');
}
expect(rowCount($database, 'imp_unique') === 0, 'O: rollback verified against the database under observation');

// Unobserved path is unchanged: without a scope, commit/rollback stay "Not measured".
$performance = new ImportPerformanceTracker();
$importer->importTracked('imp_items', [['name' => 'plain', 'score' => '3']], false, $performance);
$plainReport = $performance->report();
expect($plainReport->commitDurationMs === null && $plainReport->rollbackDurationMs === null, 'O: unobserved import keeps Not measured');
expect($plainReport->physicalCommitCount === null, 'O: unobserved import has no commit count');

// Successive physical transactions in one scope are all counted.
$performance = new ImportPerformanceTracker();
$database->withTransactionObserver(new ImportTransactionObserver($performance), function () use ($database): void {
    $database->transaction(function (): void {});
    $database->transaction(function (): void {});
});
$successiveReport = $performance->report();
expect($successiveReport->physicalCommitCount === 2, 'O: two successive physical transactions both counted');
expect($successiveReport->physicalRollbackCount === null || $successiveReport->physicalRollbackCount === 0, 'O: successive commits, no rollbacks (never attempted = never measured)');
expect($successiveReport->commitDurationMs !== null, 'O: successive commits summed into one measured duration');

// Legacy entries (written before this instrumentation) stay readable and
// render as "Not measured" — no fabricated values.
$legacy = ImportPerformanceReport::fromArray([
    'totalDurationMs' => 5.0,
    'startMemoryBytes' => 1000,
    'peakMemoryBytes' => 2000,
    'transactionMode' => 'Single transaction (atomic all-or-nothing)',
    'transactionState' => 'committed',
    'transactionCount' => 1,
]);
expect($legacy !== null, 'O: legacy report entry parses');
expect($legacy->commitDurationMs === null && $legacy->rollbackDurationMs === null, 'O: legacy entry has no commit/rollback duration');
expect($legacy->physicalCommitCount === null && $legacy->failedCommitCount === null, 'O: legacy entry has no observation counters');

$cleanup();
echo "IMPORT_PERFORMANCE_REPORT_TESTS_OK\n";
