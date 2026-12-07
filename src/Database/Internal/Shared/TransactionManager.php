<?php

declare(strict_types=1);

namespace Zara\Database\Internal\Shared;

use Psr\Log\LoggerInterface;
use Zara\Database\Exceptions\TransactionException;
use Zara\Database\Instrumentation\TransactionEvent;
use Zara\Database\Instrumentation\TransactionObserverInterface;
use Zara\Database\Instrumentation\TransactionOperation;

/**
 * Tracks transaction nesting depth and translates begin/commit/rollback calls into
 * either a real PDO transaction (outermost level) or a SAVEPOINT (nested levels),
 * so a method wrapped in a transaction can safely call another method that also
 * wraps itself in a transaction.
 *
 * An optional TransactionObserver can be installed per instance (never a static
 * registry) to receive one event per operation actually attempted against the
 * PDO, successful or failed. The observer is pure instrumentation: installing
 * none leaves every code path byte-for-byte identical, and an observer that
 * throws is isolated — the database exception, the depth bookkeeping and the
 * logs are never affected. Durations are taken with hrtime(true) around the
 * PDO call only; no transactional statement is ever issued for measurement.
 */
final class TransactionManager
{
    private int $depth = 0;

    private ?TransactionObserverInterface $observer = null;

    /**
     * Monotone acquisition counter. Incremented only when a transaction is
     * actually acquired — a successful outermost begin, or the adoption of a
     * transaction already open on a reused connection. A failed begin
     * consumes nothing, so identifiers have no gaps caused by failures and
     * are never reused within the lifetime of this instance.
     */
    private int $transactionSequence = 0;

    /**
     * Identifier of the currently open (outermost) transaction, or null when
     * no transaction is open. Savepoint operations and failed commits or
     * rollbacks keep reporting it: a transaction that failed to end is still
     * open, exactly like the depth it leaves untouched.
     */
    private ?int $currentTransactionId = null;

    public function __construct(private readonly ?LoggerInterface $logger = null)
    {
    }

    public function depth(): int
    {
        return $this->depth;
    }

    /**
     * Installs (or removes) the observer and returns the previously installed
     * one, so scoped installation can restore it in a finally block —
     * including nested scopes, which restore their parent's observer.
     */
    public function setTransactionObserver(?TransactionObserverInterface $observer): ?TransactionObserverInterface
    {
        $previous = $this->observer;
        $this->observer = $observer;

        return $previous;
    }

    /**
     * @throws TransactionException
     */
    public function begin(\PDO $pdo): void
    {
        $isOutermost = $this->depth === 0;

        try {
            if ($isOutermost) {
                $start = hrtime(true);
                $succeeded = false;
                $failureMessage = null;
                try {
                    $pdo->beginTransaction();
                    $succeeded = true;
                    $this->transactionSequence++;
                    $this->currentTransactionId = $this->transactionSequence;
                    $this->logger?->info('Transaction started');
                } catch (\PDOException $e) {
                    $failureMessage = $e->getMessage();
                    throw $e;
                } finally {
                    $this->notify(new TransactionEvent(
                        operation: TransactionOperation::BeginTransaction,
                        depthBefore: $this->depth,
                        depthAfter: $succeeded ? $this->depth + 1 : $this->depth,
                        durationMs: (hrtime(true) - $start) / 1e6,
                        succeeded: $succeeded,
                        // No transaction existed when the begin failed, so
                        // there is nothing to belong to — and no identifier
                        // was consumed by the failed attempt.
                        transactionId: $succeeded ? $this->currentTransactionId : null,
                        errorMessage: $failureMessage,
                        startedAtNs: $start,
                    ));
                }
                $this->depth++;
            } else {
                $savepoint = $this->savepointName($this->depth);
                $start = hrtime(true);
                $succeeded = false;
                $failureMessage = null;
                try {
                    $pdo->exec('SAVEPOINT ' . $savepoint);
                    $succeeded = true;
                    $this->logger?->info('Savepoint created: ' . $savepoint);
                } catch (\PDOException $e) {
                    $failureMessage = $e->getMessage();
                    throw $e;
                } finally {
                    $this->notify(new TransactionEvent(
                        operation: TransactionOperation::CreateSavepoint,
                        depthBefore: $this->depth,
                        depthAfter: $succeeded ? $this->depth + 1 : $this->depth,
                        durationMs: (hrtime(true) - $start) / 1e6,
                        succeeded: $succeeded,
                        transactionId: $this->currentTransactionId,
                        savepointName: $savepoint,
                        errorMessage: $failureMessage,
                        startedAtNs: $start,
                    ));
                }
                $this->depth++;
            }
        } catch (\PDOException $e) {
            $this->logger?->error('Transaction start failed: ' . $e->getMessage());
            throw new TransactionException('Transaction start failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @throws TransactionException
     */
    public function commit(\PDO $pdo): void
    {
        if ($this->depth === 0) {
            throw new TransactionException('No active transaction to commit');
        }

        // Compute what to do from the depth as it stands *before* touching it: if
        // the PDO operation below throws, $this->depth must still reflect reality
        // (a transaction that failed to commit is still open), not silently look
        // like it was already closed.
        $isOutermost = $this->depth === 1;

        try {
            if ($isOutermost) {
                $start = hrtime(true);
                $succeeded = false;
                $failureMessage = null;
                try {
                    $pdo->commit();
                    $succeeded = true;
                    $this->logger?->info('Transaction committed');
                } catch (\PDOException $e) {
                    $failureMessage = $e->getMessage();
                    throw $e;
                } finally {
                    $this->notify(new TransactionEvent(
                        operation: TransactionOperation::Commit,
                        depthBefore: $this->depth,
                        depthAfter: $succeeded ? $this->depth - 1 : $this->depth,
                        durationMs: (hrtime(true) - $start) / 1e6,
                        succeeded: $succeeded,
                        transactionId: $this->currentTransactionId,
                        errorMessage: $failureMessage,
                        startedAtNs: $start,
                    ));
                }
                $this->currentTransactionId = null;
            } else {
                $savepoint = $this->savepointName($this->depth - 1);
                $start = hrtime(true);
                $succeeded = false;
                $failureMessage = null;
                try {
                    $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                    $succeeded = true;
                    $this->logger?->info('Savepoint released: ' . $savepoint);
                } catch (\PDOException $e) {
                    $failureMessage = $e->getMessage();
                    throw $e;
                } finally {
                    $this->notify(new TransactionEvent(
                        operation: TransactionOperation::ReleaseSavepoint,
                        depthBefore: $this->depth,
                        depthAfter: $succeeded ? $this->depth - 1 : $this->depth,
                        durationMs: (hrtime(true) - $start) / 1e6,
                        succeeded: $succeeded,
                        transactionId: $this->currentTransactionId,
                        savepointName: $savepoint,
                        errorMessage: $failureMessage,
                        startedAtNs: $start,
                    ));
                }
            }
            $this->depth--;
        } catch (\PDOException $e) {
            $this->logger?->error('Transaction commit failed: ' . $e->getMessage());
            throw new TransactionException('Transaction commit failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @throws TransactionException
     */
    public function rollback(\PDO $pdo): void
    {
        if ($this->depth === 0) {
            throw new TransactionException('No active transaction to roll back');
        }

        $isOutermost = $this->depth === 1;

        try {
            if ($isOutermost) {
                $start = hrtime(true);
                $succeeded = false;
                $failureMessage = null;
                try {
                    $pdo->rollBack();
                    $succeeded = true;
                    $this->logger?->info('Transaction rolled back');
                } catch (\PDOException $e) {
                    $failureMessage = $e->getMessage();
                    throw $e;
                } finally {
                    $this->notify(new TransactionEvent(
                        operation: TransactionOperation::Rollback,
                        depthBefore: $this->depth,
                        depthAfter: $succeeded ? $this->depth - 1 : $this->depth,
                        durationMs: (hrtime(true) - $start) / 1e6,
                        succeeded: $succeeded,
                        transactionId: $this->currentTransactionId,
                        errorMessage: $failureMessage,
                        startedAtNs: $start,
                    ));
                }
                $this->currentTransactionId = null;
            } else {
                $savepoint = $this->savepointName($this->depth - 1);
                $start = hrtime(true);
                $succeeded = false;
                $failureMessage = null;
                try {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $succeeded = true;
                    $this->logger?->info('Rolled back to savepoint: ' . $savepoint);
                } catch (\PDOException $e) {
                    $failureMessage = $e->getMessage();
                    throw $e;
                } finally {
                    $this->notify(new TransactionEvent(
                        operation: TransactionOperation::RollbackToSavepoint,
                        depthBefore: $this->depth,
                        depthAfter: $succeeded ? $this->depth - 1 : $this->depth,
                        durationMs: (hrtime(true) - $start) / 1e6,
                        succeeded: $succeeded,
                        transactionId: $this->currentTransactionId,
                        savepointName: $savepoint,
                        errorMessage: $failureMessage,
                        startedAtNs: $start,
                    ));
                }
            }
            $this->depth--;
        } catch (\PDOException $e) {
            $this->logger?->error('Transaction rollback failed: ' . $e->getMessage());
            throw new TransactionException('Transaction rollback failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /** Resets to a clean state, e.g. after a disconnect discards the underlying connection. */
    public function reset(): void
    {
        $this->depth = 0;
        $this->currentTransactionId = null;
    }

    /**
     * Adopts a transaction that is already open on the underlying PDO but that
     * this manager does not know about. This happens when a persistent PDO
     * connection is reused across requests: the transaction was begun by a
     * previous request, the PDO — and the server-side transaction it holds —
     * survived the request shutdown, while this fresh instance's depth started
     * back at zero. The adopted transaction is tracked as the outermost level
     * (depth 1), which is what every current caller opens.
     *
     * The adopted transaction receives a valid internal identifier — its
     * commit or rollback must be correlatable — but no event is emitted:
     * nothing was measured, the transaction began long before this
     * observation started. Emitting a synthetic BeginTransaction would fake
     * a measurement that never happened.
     */
    public function adoptOpenTransaction(): void
    {
        if ($this->depth === 0) {
            $this->transactionSequence++;
            $this->currentTransactionId = $this->transactionSequence;
            $this->depth = 1;
            $this->logger?->info('Adopted a transaction already open on the reused connection');
        }
    }

    private function savepointName(int $depth): string
    {
        return 'zara_sp_' . $depth;
    }

    /**
     * Delivers one event to the observer, isolating any failure: an observer
     * is measurement code and must never turn a successful commit into an
     * exception, mask a database failure, or leak into the transaction flow.
     * Swallowed silently — the database layer's own logging of the operation
     * is unaffected either way.
     */
    private function notify(TransactionEvent $event): void
    {
        if ($this->observer === null) {
            return;
        }

        try {
            $this->observer->record($event);
        } catch (\Throwable) {
            // Observation must never alter transactional behaviour.
        }
    }
}
