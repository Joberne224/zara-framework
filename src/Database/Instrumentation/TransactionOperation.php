<?php

declare(strict_types=1);

namespace Zara\Database\Instrumentation;

/**
 * The transactional operations TransactionManager can run against the
 * underlying PDO. Every case is a distinct, directly measurable call: there
 * is no grouping and no requalification — a RELEASE SAVEPOINT is never
 * reported as a commit, and a ROLLBACK TO SAVEPOINT is never reported as a
 * rollback.
 */
enum TransactionOperation
{
    /** Outermost begin: a real PDO transaction is opened. */
    case BeginTransaction;

    /** Nested begin: a SAVEPOINT is created inside the open transaction. */
    case CreateSavepoint;

    /** Outermost commit: PDO::commit(). */
    case Commit;

    /** Nested commit: RELEASE SAVEPOINT. */
    case ReleaseSavepoint;

    /** Outermost rollback: PDO::rollBack(). */
    case Rollback;

    /** Nested rollback: ROLLBACK TO SAVEPOINT. */
    case RollbackToSavepoint;

    /**
     * Whether the operation touches the physical transaction of the
     * connection (true) or only a savepoint inside it (false). Determined
     * solely by the operation, so observers never have to re-derive it and
     * durations can never be mixed up between the two natures.
     */
    public function nature(): string
    {
        return $this === self::BeginTransaction
            || $this === self::Commit
            || $this === self::Rollback
            ? 'physical'
            : 'logical';
    }
}
