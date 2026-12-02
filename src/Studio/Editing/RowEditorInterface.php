<?php

declare(strict_types=1);

namespace Zara\Studio\Editing;

interface RowEditorInterface
{
    /**
     * @param array<string, string|null> $values column => raw form value
     *                                           (null = explicit SQL NULL)
     * @return int|string last insert id when the engine gives one
     */
    public function create(string $table, array $values): int|string;

    /**
     * @param array<string, string|null> $key    every primary key column => raw value
     * @param array<string, string|null> $values column => raw form value
     * @return int number of affected rows
     */
    public function update(string $table, array $key, array $values): int;

    /**
     * @param array<string, string|null> $key every primary key column => raw value
     */
    public function delete(string $table, array $key): int;
}
