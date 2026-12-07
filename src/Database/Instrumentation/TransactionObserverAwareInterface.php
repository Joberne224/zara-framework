<?php

declare(strict_types=1);

namespace Zara\Database\Instrumentation;

/**
 * Capability of a database able to scope a transaction observer to a piece
 * of work. Deliberately a dedicated interface rather than a method on
 * DatabaseInterface: observation is optional instrumentation, and widening
 * the main contract for every implementor is not justified. Consumers check
 * for the capability (instanceof) and degrade gracefully — running the work
 * unobserved — when a driver does not implement it.
 */
interface TransactionObserverAwareInterface
{
    /**
     * Run $work with $observer receiving the transactional events of this
     * database, and restore the previously installed observer afterwards —
     * including when $work throws. The scope is exclusive for its duration:
     * every event emitted while it runs belongs to the work being observed,
     * which is why the observer does not need to filter events by
     * transaction id to aggregate them.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    public function withTransactionObserver(TransactionObserverInterface $observer, callable $work): mixed;
}
