<?php

declare(strict_types=1);

namespace Zara\Studio\Database;

interface StudioDatabaseProvisionerInterface
{
    /** Returns a safe configuration message, or null when provisioning is configured. */
    public function configurationError(): ?string;

    /** @return array{databases: list<array<string, mixed>>, databaseCount: int, tableCount: int|null, totalSizeBytes: int, storageLabel: string} */
    public function inventory(): array;

    /** @return array<string, mixed> */
    public function databaseOverview(string $name): array;

    /** Creates a database through a separate server-level connection. */
    public function createDatabase(string $name, ?string $collation = null): void;

    /** Drops a database after typed-name confirmation; protected databases are rejected. */
    public function dropDatabase(string $name, string $confirmation): void;
}
