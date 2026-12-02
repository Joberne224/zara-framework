<?php

declare(strict_types=1);

namespace Zara\Studio\Migrations;

use Throwable;
use Zara\Database\DatabaseInterface;
use Zara\Database\Migrations\Internal\MigrationRepository;
use Zara\Database\Migrations\Internal\MigrationFileScanner;
use Zara\Database\Schema\SchemaIdentifier;

/**
 * The dashboard's read model: what is on disk, what the database says was
 * applied, and therefore what the next migrate() or rollback() would touch.
 *
 * The repository only exposes getApplied() (names, no batch), so this class
 * reads the configured history table directly through DatabaseInterface.
 * A missing table means the runner has never run, which is reported as
 * "nothing applied yet".
 */
final class AppliedMigrations
{
    private readonly string $table;

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly MigrationFileScanner $scanner,
        string $table = MigrationRepository::DEFAULT_TABLE,
    ) {
        $this->table = SchemaIdentifier::validate($table);
    }

    /**
     * @return array{
     *     appliedRows: list<array{migration: string, batch: int, applied_at: string}>,
     *     pending: list<string>,
     *     lastBatch: list<string>,
     * }
     */
    public function snapshot(): array
    {
        $known = $this->scanner->scan();
        $appliedRows = [];

        try {
            $appliedRows = $this->db->query(
                'SELECT migration, batch, applied_at FROM '
                    . $this->db->quoteIdentifier($this->table)
                    . ' ORDER BY id ASC'
            );
        } catch (Throwable) {
            // The table is created by MigrationRepository::ensureTableExists()
            // on the first run: its absence is a valid "nothing applied" state,
            // not an error the dashboard should surface.
        }

        $appliedRows = array_values(array_filter($appliedRows, 'is_array'));
        $appliedNames = array_map(
            static fn (array $row): string => (string) $row['migration'],
            $appliedRows
        );

        $batches = array_map(
            static fn (array $row): int => (int) $row['batch'],
            $appliedRows
        );
        $lastBatchNumber = $batches === [] ? 0 : max($batches);

        $lastBatch = array_values(array_map(
            static fn (array $row): string => (string) $row['migration'],
            array_filter(
                $appliedRows,
                static fn (array $row): bool => (int) $row['batch'] === $lastBatchNumber && $lastBatchNumber > 0
            )
        ));

        return [
            'appliedRows' => array_map(
                static fn (array $row): array => [
                    'migration' => (string) $row['migration'],
                    'batch' => (int) $row['batch'],
                    'applied_at' => (string) ($row['applied_at'] ?? ''),
                ],
                $appliedRows
            ),
            'pending' => array_values(array_diff($known, $appliedNames)),
            'lastBatch' => $lastBatch,
        ];
    }
}
