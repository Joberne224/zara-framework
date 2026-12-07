<?php

declare(strict_types=1);

namespace Zara\Database\Instrumentation;

/**
 * One observed transactional attempt, successful or failed.
 *
 * The event describes exactly one call the TransactionManager made against
 * the PDO (or one SAVEPOINT statement it issued). Durations always cover the
 * whole attempt, including a failed one: the time a failed commit or
 * rollback spent before failing is a real cost and is never discarded.
 *
 * transactionId identifies the transaction the operation belongs to. It is
 * null only for a failed outermost begin — at that point no transaction
 * exists to belong to, and no identifier is consumed. Every other operation
 * (including a failed commit or rollback, which leave the transaction open)
 * carries the identifier of its transaction. The identifier is unique for
 * the lifetime of one TransactionManager instance and is assigned both by a
 * successful begin and by the adoption of a transaction already open on a
 * reused persistent connection (adoption emits no event).
 */
final class TransactionEvent
{
    public function __construct(
        public readonly TransactionOperation $operation,
        /** Transaction nesting depth before the operation ran. */
        public readonly int $depthBefore,
        /**
         * Nesting depth after the operation ran. Equal to depthBefore when
         * the operation failed: the manager never decrements the depth of a
         * transaction that failed to end, nor increments the depth of a
         * transaction that failed to start.
         */
        public readonly int $depthAfter,
        /** Duration of the whole attempt in milliseconds (monotone clock). */
        public readonly float $durationMs,
        public readonly bool $succeeded,
        /** null only for a failed outermost begin (no transaction existed). */
        public readonly ?int $transactionId,
        /** 'zara_sp_N' for the three savepoint operations, null otherwise. */
        public readonly ?string $savepointName = null,
        /**
         * Failure message extracted by the manager (the same text it logs).
         * The raw PDOException is deliberately not carried: observers are
         * measurement code and must not become a channel for driver messages
         * that may quote SQL.
         */
        public readonly ?string $errorMessage = null,
        /** hrtime(true) reading taken immediately before the attempt. */
        public readonly int $startedAtNs = 0,
    ) {
    }
}
