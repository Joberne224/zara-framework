<?php

declare(strict_types=1);

namespace Zara\Studio\Performance;

/**
 * Immutable result of one measured Studio operation. Only real measurements
 * are carried; unavailable metrics stay null and the UI presents them as
 * "not measured" instead of inventing values.
 *
 * toArray()/fromArray() mirror the session import-history conventions: the
 * stored shape is complete, and fromArray() tolerates entries written by
 * older Studio versions.
 */
final class ImportPerformanceReport
{
    /**
     * @param array<string, float> $steps step name → duration in milliseconds
     */
    public function __construct(
        public readonly float $totalDurationMs,
        public readonly int $startMemoryBytes,
        public readonly int $peakMemoryBytes,
        public readonly ?int $throughput,
        public readonly ?string $throughputUnit,
        public readonly ?int $rowsRead,
        public readonly ?int $rowsImported,
        public readonly ?int $rowsIgnored,
        public readonly ?int $rowsRejected,
        public readonly ?int $statements,
        public readonly ?int $affectedRows,
        public readonly ?int $returnedRows,
        public readonly string $transactionMode,
        public readonly string $transactionState,
        public readonly ?int $transactionCount,
        /**
         * Physical (real PDO transaction) durations: sum over ALL attempts,
         * success and failure alike, of the time the database layer spent in
         * the commit/rollback call. Null when no transaction observation was
         * available (legacy entries, or an unobservable driver).
         */
        public readonly ?float $commitDurationMs,
        public readonly ?float $rollbackDurationMs,
        /** Logical (savepoint) counterparts — never summed with the physical ones. */
        public readonly ?float $logicalCommitDurationMs,
        public readonly ?float $logicalRollbackDurationMs,
        /** Successful operations only. */
        public readonly ?int $physicalCommitCount,
        public readonly ?int $physicalRollbackCount,
        public readonly ?int $logicalCommitCount,
        public readonly ?int $logicalRollbackCount,
        /** Attempts that failed, physical and logical combined per direction. */
        public readonly ?int $failedCommitCount,
        public readonly ?int $failedRollbackCount,
        public readonly ?string $recovery,
        public readonly array $steps,
        public readonly string $completedAt,
    ) {
    }

    public function durationLabel(): string
    {
        return $this->totalDurationMs >= 1000
            ? sprintf('%.2f s', $this->totalDurationMs / 1000)
            : sprintf('%.1f ms', $this->totalDurationMs);
    }

    public function peakMemoryLabel(): string
    {
        return self::formatBytes($this->peakMemoryBytes);
    }

    public function startMemoryLabel(): string
    {
        return self::formatBytes($this->startMemoryBytes);
    }

    public function throughputLabel(): ?string
    {
        return $this->throughput === null
            ? null
            : sprintf('%s %s', number_format($this->throughput), $this->throughputUnit ?? 'units/s');
    }

    public function committed(): bool
    {
        return $this->transactionState === 'committed';
    }

    public function rolledBack(): bool
    {
        return $this->transactionState === 'rolled-back';
    }

    public function toArray(): array
    {
        return [
            'totalDurationMs' => $this->totalDurationMs,
            'startMemoryBytes' => $this->startMemoryBytes,
            'peakMemoryBytes' => $this->peakMemoryBytes,
            'throughput' => $this->throughput,
            'throughputUnit' => $this->throughputUnit,
            'rowsRead' => $this->rowsRead,
            'rowsImported' => $this->rowsImported,
            'rowsIgnored' => $this->rowsIgnored,
            'rowsRejected' => $this->rowsRejected,
            'statements' => $this->statements,
            'affectedRows' => $this->affectedRows,
            'returnedRows' => $this->returnedRows,
            'transactionMode' => $this->transactionMode,
            'transactionState' => $this->transactionState,
            'transactionCount' => $this->transactionCount,
            'commitDurationMs' => $this->commitDurationMs,
            'rollbackDurationMs' => $this->rollbackDurationMs,
            'logicalCommitDurationMs' => $this->logicalCommitDurationMs,
            'logicalRollbackDurationMs' => $this->logicalRollbackDurationMs,
            'physicalCommitCount' => $this->physicalCommitCount,
            'physicalRollbackCount' => $this->physicalRollbackCount,
            'logicalCommitCount' => $this->logicalCommitCount,
            'logicalRollbackCount' => $this->logicalRollbackCount,
            'failedCommitCount' => $this->failedCommitCount,
            'failedRollbackCount' => $this->failedRollbackCount,
            'recovery' => $this->recovery,
            'steps' => $this->steps,
            'completedAt' => $this->completedAt,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $duration = $data['totalDurationMs'] ?? null;
        if (!is_numeric($duration) || !is_numeric($data['startMemoryBytes'] ?? null) || !is_numeric($data['peakMemoryBytes'] ?? null)) {
            return null;
        }
        $int = static fn (mixed $value): ?int => is_numeric($value) ? (int) $value : null;
        $float = static fn (mixed $value): ?float => is_numeric($value) ? (float) $value : null;
        $steps = [];
        foreach ($data['steps'] ?? [] as $name => $ms) {
            if (is_string($name) && is_numeric($ms)) {
                $steps[$name] = (float) $ms;
            }
        }

        return new self(
            totalDurationMs: (float) $duration,
            startMemoryBytes: (int) $data['startMemoryBytes'],
            peakMemoryBytes: (int) $data['peakMemoryBytes'],
            throughput: $int($data['throughput'] ?? null),
            throughputUnit: isset($data['throughputUnit']) && is_string($data['throughputUnit']) ? $data['throughputUnit'] : null,
            rowsRead: $int($data['rowsRead'] ?? null),
            rowsImported: $int($data['rowsImported'] ?? null),
            rowsIgnored: $int($data['rowsIgnored'] ?? null),
            rowsRejected: $int($data['rowsRejected'] ?? null),
            statements: $int($data['statements'] ?? null),
            affectedRows: $int($data['affectedRows'] ?? null),
            returnedRows: $int($data['returnedRows'] ?? null),
            transactionMode: is_string($data['transactionMode'] ?? null) ? $data['transactionMode'] : 'none',
            transactionState: is_string($data['transactionState'] ?? null) ? $data['transactionState'] : 'not-applicable',
            transactionCount: $int($data['transactionCount'] ?? null),
            commitDurationMs: $float($data['commitDurationMs'] ?? null),
            rollbackDurationMs: $float($data['rollbackDurationMs'] ?? null),
            logicalCommitDurationMs: $float($data['logicalCommitDurationMs'] ?? null),
            logicalRollbackDurationMs: $float($data['logicalRollbackDurationMs'] ?? null),
            physicalCommitCount: $int($data['physicalCommitCount'] ?? null),
            physicalRollbackCount: $int($data['physicalRollbackCount'] ?? null),
            logicalCommitCount: $int($data['logicalCommitCount'] ?? null),
            logicalRollbackCount: $int($data['logicalRollbackCount'] ?? null),
            failedCommitCount: $int($data['failedCommitCount'] ?? null),
            failedRollbackCount: $int($data['failedRollbackCount'] ?? null),
            recovery: isset($data['recovery']) && is_string($data['recovery']) ? $data['recovery'] : null,
            steps: $steps,
            completedAt: is_string($data['completedAt'] ?? null) ? $data['completedAt'] : '',
        );
    }

    private static function formatBytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1_048_576 => sprintf('%.2f MiB', $bytes / 1_048_576),
            $bytes >= 1024 => sprintf('%.1f KiB', $bytes / 1024),
            default => sprintf('%d B', $bytes),
        };
    }
}
