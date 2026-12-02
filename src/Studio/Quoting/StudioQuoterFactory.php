<?php

declare(strict_types=1);

namespace Zara\Studio\Quoting;

use Zara\Database\DatabaseInterface;
use Zara\Database\MysqlDatabase;
use Zara\Database\PostgresDatabase;
use Zara\Database\SqliteDatabase;

/**
 * Picks the quoter dialect matching the live connection, the same way
 * SchemaGrammarFactory::forDatabase() picks a grammar — the driver is
 * known from the DatabaseInterface implementation, not from DB_DRIVER.
 */
final class StudioQuoterFactory
{
    public static function forDatabase(DatabaseInterface $database): SqlQuoterInterface
    {
        return match (true) {
            $database instanceof MysqlDatabase    => new MysqlQuoter(),
            $database instanceof PostgresDatabase => new PostgresQuoter(),
            $database instanceof SqliteDatabase   => new SqliteQuoter(),
            default => throw new \LogicException(
                sprintf('No Studio quoter available for database class "%s".', $database::class)
            ),
        };
    }

    private function __construct()
    {
        // Static-only factory, never instantiated.
    }
}
