<?php

declare(strict_types=1);

namespace Zara\Studio\Quoting;

/**
 * Escapes identifiers and LIKE patterns for SQL text built at runtime from
 * schema-discovered names.
 *
 * Unlike the framework's per-driver IdentifierQuoter (which allowlists
 * [a-zA-Z0-9_] and therefore cannot express names such as "order-date"),
 * this quoter accepts any name that can be delimited-escaped, and rejects
 * only the cases where no safe escaping exists. Every fragment of SQL text
 * Studio interpolates must come out of this interface — values always go
 * through bound placeholders.
 */
interface SqlQuoterInterface
{
    public function quoteTable(string $table): string;

    public function quoteColumn(string $column): string;

    /** Qualified "table.column" reference; each segment quoted independently. */
    public function quoteQualified(string $table, string $column): string;

    /**
     * Escapes LIKE metacharacters so the value matches literally, WITHOUT
     * adding any wildcard wrapping.
     */
    public function escapeLike(string $value): string;

    /** Pattern for "value%". */
    public function likeStartsWith(string $value): string;

    /** Pattern for "%value". */
    public function likeEndsWith(string $value): string;

    /** Pattern for "%value%". */
    public function likeContains(string $value): string;

    /**
     * Dialect clause appended to a LIKE expression whose pattern went
     * through escapeLike(), e.g. " ESCAPE '!'". Empty string when the
     * dialect's native escape character is the one used.
     */
    public function likeEscapeClause(): string;
}
