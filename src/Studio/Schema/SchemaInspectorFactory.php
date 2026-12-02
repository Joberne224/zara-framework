<?php

declare(strict_types=1);

namespace Zara\Studio\Schema;

use Zara\Database\DatabaseInterface;
use Zara\Database\MysqlDatabase;
use Zara\Database\PostgresDatabase;
use Zara\Database\SqliteDatabase;
use Zara\Studio\Quoting\SqlQuoterInterface;
use Zara\Studio\Quoting\StudioQuoterFactory;

/**
 * Binds the inspector dialect to the live connection, mirroring
 * SchemaGrammarFactory::forDatabase() — the driver class is the source of
 * truth, never DB_DRIVER.
 */
final class SchemaInspectorFactory
{
    public static function forDatabase(DatabaseInterface $database, ?SqlQuoterInterface $quoter = null): SchemaInspectorInterface
    {
        $quoter ??= StudioQuoterFactory::forDatabase($database);

        return match (true) {
            $database instanceof MysqlDatabase    => new MysqlSchemaInspector($database, $quoter),
            $database instanceof PostgresDatabase => new PostgresSchemaInspector($database, $quoter),
            $database instanceof SqliteDatabase   => new SqliteSchemaInspector($database, $quoter),
            default => throw new \LogicException(
                sprintf('No Studio schema inspector available for database class "%s".', $database::class)
            ),
        };
    }

    private function __construct()
    {
        // Static-only factory, never instantiated.
    }
}
