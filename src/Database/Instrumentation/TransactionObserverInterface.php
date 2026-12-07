<?php

declare(strict_types=1);

namespace Zara\Database\Instrumentation;

/**
 * Optional observer notified once per transactional attempt made by a
 * TransactionManager (see TransactionEvent).
 *
 * The observation must never alter transactional behaviour: implementations
 * must not throw (an exception thrown by an observer is isolated by the
 * manager and never replaces the database exception), must not run their own
 * transactional statements against the connection, and must return quickly —
 * the notification runs inside the begin/commit/rollback call path.
 *
 * Observers are installed per TransactionManager instance (never through a
 * static registry) so that concurrent operations on different connections
 * cannot observe each other.
 */
interface TransactionObserverInterface
{
    public function record(TransactionEvent $event): void;
}
