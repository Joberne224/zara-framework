<?php

declare(strict_types=1);

namespace Zara\Studio\Performance;

use Throwable;

/**
 * Studio-internal performance tracker for long-running Studio operations
 * (imports today, other operations later).
 *
 * Deliberately independent from the application Profiler
 * (Zara\Core\Debug\Profiler): Studio runs outside any application context, so
 * it must not depend on or drive application profiling services.
 *
 * Measurements are real, never simulated:
 * - Durations use PHP's monotone clock (hrtime), immune to wall-clock changes.
 * - Memory is read from the runtime: current usage at tracker start and the
 *   process-wide peak at report time (memory_get_peak_usage).
 * - Transaction state is recorded from the actual outcome of the wrapped
 *   transaction call — committed only when the callback returned, rolled back
 *   only when it threw.
 *
 * Durations of commit and rollback alone are not measured by the importer:
 * they happen inside the database layer. When an observation scope is
 * available (TransactionObserverAwareInterface, implemented by every SQL
 * database), the ImportTransactionObserver adapter feeds the real per-attempt
 * durations measured by the database layer's TransactionManager; without a
 * scope they stay null and the UI says so.
 */
final class ImportPerformanceTracker
{
    private readonly int $startedAtNs;
    private readonly int $startMemoryBytes;

    /** @var array<string, float> step name → duration in milliseconds */
    private array $steps = [];

    private ?int $rowsRead = null;
    private ?int $rowsImported = null;
    private ?int $rowsIgnored = null;
    private ?int $rowsRejected = null;
    private ?int $statements = null;
    private ?int $affectedRows = null;
    private ?int $returnedRows = null;

    private string $transactionMode = 'none';
    private string $transactionState = 'not-applicable';
    private ?int $transactionCount = null;
    private ?string $recovery = null;

    /**
     * Transactional measurements delivered by the observation scope, when one
     * is available. Durations are sums over ALL attempts — success and
     * failure alike, a failed attempt being a real cost — while the success
     * counters count successful operations only and the failure counters
     * count the rest. Physical (real PDO transaction) and logical (savepoint)
     * operations are never mixed. "Measured" flags distinguish a genuine
     * zero from "no observation was available", which stays null in the
     * report and renders as "Not measured".
     */
    private bool $commitMeasured = false;
    private bool $rollbackMeasured = false;
    private bool $logicalCommitMeasured = false;
    private bool $logicalRollbackMeasured = false;
    private float $commitDurationTotalMs = 0.0;
    private float $rollbackDurationTotalMs = 0.0;
    private float $logicalCommitDurationTotalMs = 0.0;
    private float $logicalRollbackDurationTotalMs = 0.0;
    private int $physicalCommitCount = 0;
    private int $physicalRollbackCount = 0;
    private int $logicalCommitCount = 0;
    private int $logicalRollbackCount = 0;
    private int $failedCommitCount = 0;
    private int $failedRollbackCount = 0;

    public function __construct()
    {
        $this->startedAtNs = hrtime(true);
        $this->startMemoryBytes = memory_get_usage(true);
    }

    /**
     * Time a named step with the monotone clock and return the callback's
     * result unchanged.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public function step(string $name, callable $callback): mixed
    {
        $start = hrtime(true);
        try {
            return $callback();
        } finally {
            $this->steps[$name] = (hrtime(true) - $start) / 1e6;
        }
    }

    /**
     * Run the operation's transaction and record its real outcome. The
     * callback is responsible for actually calling the database layer; this
     * wrapper only observes committed/rolled-back and never changes the
     * transaction behaviour.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public function transaction(string $mode, int $count, callable $callback): mixed
    {
        $this->transactionMode = $mode;
        $this->transactionCount = $count;
        try {
            $result = $callback();
        } catch (Throwable $exception) {
            $this->transactionState = 'rolled-back';
            $this->recovery = sprintf(
                'Failure occurred inside the transaction; all %d transaction(s) were rolled back. The database is unchanged by this import.',
                $count,
            );
            throw $exception;
        }
        $this->transactionState = 'committed';

        return $result;
    }

    /** Record row counts actually observed by the importer. */
    public function rows(?int $read, ?int $imported, ?int $ignored = 0, ?int $rejected = 0): void
    {
        $this->rowsRead = $read;
        $this->rowsImported = $imported;
        $this->rowsIgnored = $ignored;
        $this->rowsRejected = $rejected;
    }

    /** Record statement counts for script-based operations (no row units). */
    public function statements(int $statements, int $affectedRows, int $returnedRows): void
    {
        $this->statements = $statements;
        $this->affectedRows = $affectedRows;
        $this->returnedRows = $returnedRows;
    }

    /** Reject rows observed by the importer (used when the operation fails). */
    public function rejected(int $count): void
    {
        $this->rowsRejected = $count;
    }

    /**
     * One physical commit attempt observed at the database layer (success or
     * failure). The duration of a failed attempt is included: it is a real
     * cost. Called by the observation adapter, never by the importer.
     */
    public function commitMeasured(float $durationMs, bool $succeeded): void
    {
        $this->commitMeasured = true;
        $this->commitDurationTotalMs += $durationMs;
        if ($succeeded) {
            $this->physicalCommitCount++;
        } else {
            $this->failedCommitCount++;
        }
    }

    /** One physical rollback attempt observed at the database layer. */
    public function rollbackMeasured(float $durationMs, bool $succeeded): void
    {
        $this->rollbackMeasured = true;
        $this->rollbackDurationTotalMs += $durationMs;
        if ($succeeded) {
            $this->physicalRollbackCount++;
        } else {
            $this->failedRollbackCount++;
        }
    }

    /** One savepoint release observed (the logical form of a commit). */
    public function logicalCommitMeasured(float $durationMs, bool $succeeded): void
    {
        $this->logicalCommitMeasured = true;
        $this->logicalCommitDurationTotalMs += $durationMs;
        if ($succeeded) {
            $this->logicalCommitCount++;
        } else {
            $this->failedCommitCount++;
        }
    }

    /** One rollback-to-savepoint observed (the logical form of a rollback). */
    public function logicalRollbackMeasured(float $durationMs, bool $succeeded): void
    {
        $this->logicalRollbackMeasured = true;
        $this->logicalRollbackDurationTotalMs += $durationMs;
        if ($succeeded) {
            $this->logicalRollbackCount++;
        } else {
            $this->failedRollbackCount++;
        }
    }

    /** Build the immutable report from the real measurements taken so far. */
    public function report(): ImportPerformanceReport
    {
        $durationMs = (hrtime(true) - $this->startedAtNs) / 1e6;

        $throughput = null;
        $throughputUnit = null;
        $seconds = $durationMs / 1000;
        if ($seconds > 0) {
            if ($this->rowsImported !== null && $this->rowsImported > 0) {
                $throughput = (int) round($this->rowsImported / $seconds);
                $throughputUnit = 'rows/s';
            } elseif ($this->statements !== null && $this->statements > 0) {
                $throughput = (int) round($this->statements / $seconds);
                $throughputUnit = 'statements/s';
            }
        }

        return new ImportPerformanceReport(
            totalDurationMs: $durationMs,
            startMemoryBytes: $this->startMemoryBytes,
            peakMemoryBytes: memory_get_peak_usage(true),
            throughput: $throughput,
            throughputUnit: $throughputUnit,
            rowsRead: $this->rowsRead,
            rowsImported: $this->rowsImported,
            rowsIgnored: $this->rowsIgnored,
            rowsRejected: $this->rowsRejected,
            statements: $this->statements,
            affectedRows: $this->affectedRows,
            returnedRows: $this->returnedRows,
            transactionMode: $this->transactionMode,
            transactionState: $this->transactionState,
            transactionCount: $this->transactionCount,
            commitDurationMs: $this->commitMeasured ? $this->commitDurationTotalMs : null,
            rollbackDurationMs: $this->rollbackMeasured ? $this->rollbackDurationTotalMs : null,
            logicalCommitDurationMs: $this->logicalCommitMeasured ? $this->logicalCommitDurationTotalMs : null,
            logicalRollbackDurationMs: $this->logicalRollbackMeasured ? $this->logicalRollbackDurationTotalMs : null,
            physicalCommitCount: $this->commitMeasured ? $this->physicalCommitCount : null,
            physicalRollbackCount: $this->rollbackMeasured ? $this->physicalRollbackCount : null,
            logicalCommitCount: $this->logicalCommitMeasured ? $this->logicalCommitCount : null,
            logicalRollbackCount: $this->logicalRollbackMeasured ? $this->logicalRollbackCount : null,
            failedCommitCount: ($this->commitMeasured || $this->logicalCommitMeasured) ? $this->failedCommitCount : null,
            failedRollbackCount: ($this->rollbackMeasured || $this->logicalRollbackMeasured) ? $this->failedRollbackCount : null,
            recovery: $this->recovery,
            steps: $this->steps,
            completedAt: gmdate('Y-m-d H:i:s') . ' UTC',
        );
    }
}
