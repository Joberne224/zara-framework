<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

use Zara\Core\Config\Env;
use Zara\Core\Http\Interfaces\SessionInterface;

/**
 * Manages the server-side query history for a user session.
 * Stores query history in the session to avoid database dependencies.
 *
 * History is intentionally capped (default 50 entries, overridable via the
 * `STUDIO_MAX_HISTORY_ENTRIES` environment variable) so it never grows into an
 * unbounded list. Filtering, sorting and pagination are performed against the
 * stored entries so only the requested slice is materialised for the UI.
 */
final class ConsoleHistory
{
    private const SESSION_KEY = 'studio.console.history';
    public const DEFAULT_MAX_ENTRIES = 50;
    private const DEFAULT_PAGE_SIZE = 20;

    /** @var list<string> Allowed status filter values. */
    private const STATUS_FILTERS = ['all', 'success', 'failed'];

    /** @var list<string> Allowed sort fields. */
    private const SORT_FIELDS = ['date', 'duration', 'status'];

    public function __construct(
        private readonly SessionInterface $session,
        private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES,
    ) {
        if ($this->maxEntries < 1) {
            throw new \InvalidArgumentException('maxEntries must be a positive integer.');
        }
    }

    /**
     * Save a query execution to history.
     */
    public function save(ConsoleHistoryEntry $entry): void
    {
        $history = $this->getHistory();

        // Add new entry at the beginning
        array_unshift($history, $entry->toArray());

        // Limit history size (oldest entries are discarded)
        if (count($history) > $this->maxEntries) {
            $history = array_slice($history, 0, $this->maxEntries);
        }

        $this->session->set(self::SESSION_KEY, $history);
    }

    /**
     * Get all history entries (newest first).
     *
     * @return list<ConsoleHistoryEntry>
     */
    public function getAll(): array
    {
        return $this->entriesFromArray($this->getHistory());
    }

    /**
     * Get history entries matching the given filters, sorted.
     *
     * @param array<string, mixed> $filters Supported keys: search, operation, status, from, to, sort, dir
     * @return list<ConsoleHistoryEntry>
     */
    public function getFiltered(array $filters = []): array
    {
        $filters = $this->normalizeFilters($filters);
        $entries = $this->entriesFromArray($this->getHistory());

        $entries = array_values(array_filter($entries, fn (ConsoleHistoryEntry $entry) => $this->matches($entry, $filters)));
        $entries = $this->sortEntries($entries, $filters);

        return $entries;
    }

    /**
     * Get a paginated slice of the filtered history.
     *
     * Pagination is performed at the storage level: only the requested page of
     * entries is hydrated and returned, while the total count reflects the
     * full filtered set so the UI can render pager controls.
     *
     * @param array<string, mixed> $filters Supported keys: search, operation, status, from, to, sort, dir
     * @return array{entries: list<ConsoleHistoryEntry>, total: int, page: int, perPage: int, pageCount: int}
     */
    public function getPage(int $page = 1, int $perPage = self::DEFAULT_PAGE_SIZE, array $filters = []): array
    {
        if ($page < 1) {
            $page = 1;
        }
        if ($perPage < 1) {
            $perPage = self::DEFAULT_PAGE_SIZE;
        }

        $filters = $this->normalizeFilters($filters);
        $all = $this->getFiltered($filters);
        $total = count($all);

        $offset = ($page - 1) * $perPage;
        $entries = array_slice($all, $offset, $perPage, true);

        return [
            'entries' => array_values($entries),
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'pageCount' => (int) ceil($total / $perPage),
        ];
    }

    /**
     * Get a specific history entry by ID.
     */
    public function getById(string $id): ?ConsoleHistoryEntry
    {
        foreach ($this->getAll() as $entry) {
            if ($entry->id === $id) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Search history entries by query text.
     *
     * @return list<ConsoleHistoryEntry>
     */
    public function search(string $query): array
    {
        if (trim($query) === '') {
            return $this->getAll();
        }

        $query = strtolower($query);

        return array_filter(
            $this->getAll(),
            fn (ConsoleHistoryEntry $entry) => str_contains(strtolower($entry->query), $query),
        );
    }

    /**
     * Delete a specific history entry by ID.
     */
    public function delete(string $id): bool
    {
        $history = $this->getHistory();
        $deleted = false;

        foreach ($history as $index => $entry) {
            if ($entry['id'] === $id) {
                unset($history[$index]);
                $deleted = true;
                break;
            }
        }

        if ($deleted) {
            $history = array_values($history);
            $this->session->set(self::SESSION_KEY, $history);
        }

        return $deleted;
    }

    /**
     * Clear all history entries.
     *
     * This only removes the session query history. It never touches any
     * database-side audit log or security trail, which Studio does not
     * maintain separately from this session history.
     */
    public function clear(): void
    {
        $this->session->remove(self::SESSION_KEY);
    }

    /**
     * Get the number of history entries.
     */
    public function count(): int
    {
        return count($this->getHistory());
    }

    /**
     * Get recent entries (last N entries).
     *
     * @param int $limit Maximum number of entries to return
     * @return list<ConsoleHistoryEntry>
     */
    public function getRecent(int $limit = 10): array
    {
        $history = $this->getAll();

        return array_slice($history, 0, $limit);
    }

    /**
     * Get the most recent query.
     */
    public function getMostRecent(): ?ConsoleHistoryEntry
    {
        $history = $this->getAll();

        return $history[0] ?? null;
    }

    /**
     * Get the configured maximum number of retained entries.
     */
    public function getMaxEntries(): int
    {
        return $this->maxEntries;
    }

    /**
     * Get the number of entries matching the filters.
     *
     * @param array<string, mixed> $filters
     * @return int
     */
    public function countFiltered(array $filters = []): int
    {
        return count($this->getFiltered($filters));
    }

    /**
     * Get history from session.
     *
     * @return list<array<string, mixed>>
     */
    private function getHistory(): array
    {
        $history = $this->session->get(self::SESSION_KEY);

        if (!is_array($history)) {
            return [];
        }

        // Validate and filter entries
        $validHistory = [];
        foreach ($history as $entry) {
            if (is_array($entry) && isset($entry['id'], $entry['query'])) {
                $validHistory[] = $entry;
            }
        }

        return $validHistory;
    }

    /**
     * @param list<array<string, mixed>> $raw
     * @return list<ConsoleHistoryEntry>
     */
    private function entriesFromArray(array $raw): array
    {
        return array_map(fn (array $data) => ConsoleHistoryEntry::fromArray($data), $raw);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function normalizeFilters(array $filters): array
    {
        $search = $filters['search'] ?? '';
        if (!is_string($search)) {
            $search = '';
        }
        $search = trim($search);

        $operation = $filters['operation'] ?? '';
        if (!is_string($operation)) {
            $operation = '';
        }
        $operation = strtoupper(trim($operation));

        $status = $filters['status'] ?? 'all';
        if (!is_string($status) || !in_array($status, self::STATUS_FILTERS, true)) {
            $status = 'all';
        }

        $from = $filters['from'] ?? null;
        if ($from !== null && !is_numeric($from)) {
            $from = null;
        }
        $to = $filters['to'] ?? null;
        if ($to !== null && !is_numeric($to)) {
            $to = null;
        }

        $sort = $filters['sort'] ?? 'date';
        if (!is_string($sort) || !in_array($sort, self::SORT_FIELDS, true)) {
            $sort = 'date';
        }
        $dir = $filters['dir'] ?? 'desc';
        if (!is_string($dir) || !in_array(strtolower($dir), ['asc', 'desc'], true)) {
            $dir = 'desc';
        }

        return [
            'search' => $search,
            'operation' => $operation,
            'status' => $status,
            'from' => $from === null ? null : (int) $from,
            'to' => $to === null ? null : (int) $to,
            'sort' => $sort,
            'dir' => strtolower($dir),
        ];
    }

    private function matches(ConsoleHistoryEntry $entry, array $filters): bool
    {
        if ($filters['search'] !== ''
            && !str_contains(strtolower($entry->query), strtolower($filters['search']))) {
            return false;
        }

        if ($filters['operation'] !== ''
            && $entry->getOperationType() !== $filters['operation']) {
            return false;
        }

        if ($filters['status'] === 'success' && !$entry->success) {
            return false;
        }
        if ($filters['status'] === 'failed' && $entry->success) {
            return false;
        }

        if ($filters['from'] !== null && $entry->executedAt < $filters['from']) {
            return false;
        }
        if ($filters['to'] !== null && $entry->executedAt > $filters['to']) {
            return false;
        }

        return true;
    }

    /**
     * @param list<ConsoleHistoryEntry> $entries
     * @return list<ConsoleHistoryEntry>
     */
    private function sortEntries(array $entries, array $filters): array
    {
        usort($entries, fn (ConsoleHistoryEntry $a, ConsoleHistoryEntry $b) => $this->compare($a, $b, $filters));
        return $entries;
    }

    private function compare(ConsoleHistoryEntry $a, ConsoleHistoryEntry $b, array $filters): int
    {
        $direction = $filters['dir'] === 'asc' ? 1 : -1;

        switch ($filters['sort']) {
            case 'duration':
                $cmp = $a->executionTimeMs <=> $b->executionTimeMs;
                break;
            case 'status':
                // Failed entries first when descending, success first when ascending.
                $cmp = ($a->success === $b->success) ? 0 : (($a->success ? 1 : 0) <=> ($b->success ? 1 : 0));
                break;
            case 'date':
            default:
                $cmp = $a->executedAt <=> $b->executedAt;
                break;
        }

        return $cmp * $direction;
    }
}
