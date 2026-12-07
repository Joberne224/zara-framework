<?php

declare(strict_types=1);

namespace Zara\Studio\Performance;

use Zara\Database\Instrumentation\TransactionEvent;
use Zara\Database\Instrumentation\TransactionObserverInterface;
use Zara\Database\Instrumentation\TransactionOperation;

/**
 * Bridges the transactional events of the database layer into the Studio
 * import tracker. Studio-side adapter only: the database layer knows the
 * interface in Zara\Database\Instrumentation, never this class.
 *
 * The observation scope (see TransactionObserverAwareInterface) is the only
 * filter: every valid event received during the scope belongs to the import
 * being observed, including successive physical transactions and
 * transactions adopted from a reused persistent connection. Transaction ids
 * distinguish the transactions for correlation; they are never a stop
 * condition and no event is ever dropped for being "from a finished
 * transaction".
 *
 * A null transactionId (a failed outermost begin: no transaction existed)
 * carries no measurable transaction and is excluded from the aggregations.
 */
final class ImportTransactionObserver implements TransactionObserverInterface
{
    public function __construct(private readonly ImportPerformanceTracker $tracker)
    {
    }

    public function record(TransactionEvent $event): void
    {
        if ($event->transactionId === null) {
            return;
        }

        match ($event->operation) {
            TransactionOperation::Commit => $this->tracker->commitMeasured($event->durationMs, $event->succeeded),
            TransactionOperation::Rollback => $this->tracker->rollbackMeasured($event->durationMs, $event->succeeded),
            TransactionOperation::ReleaseSavepoint => $this->tracker->logicalCommitMeasured($event->durationMs, $event->succeeded),
            TransactionOperation::RollbackToSavepoint => $this->tracker->logicalRollbackMeasured($event->durationMs, $event->succeeded),
            // Begin and savepoint creation are informational: their costs
            // belong to the transaction body, not to commit or rollback.
            TransactionOperation::BeginTransaction,
            TransactionOperation::CreateSavepoint => null,
        };
    }
}
