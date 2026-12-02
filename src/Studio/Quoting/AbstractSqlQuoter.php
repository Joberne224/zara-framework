<?php

declare(strict_types=1);

namespace Zara\Studio\Quoting;

use Zara\Studio\Exception\UnsafeIdentifierException;

/**
 * Delimiter-doubling quoting shared by every dialect, plus the "!" LIKE
 * escaping used uniformly so patterns stay literal whatever the server's
 * escape conventions (e.g. MySQL's backslash, or NO_BACKSLASH_ESCAPES).
 */
abstract class AbstractSqlQuoter implements SqlQuoterInterface
{
    /** PCRE escape character for each metacharacter, keyed by the metacharacter. */
    private const LIKE_ESCAPES = ['!' => '!!', '%' => '!%', '_' => '!_'];

    private const MAX_SEGMENT_LENGTH = 64;

    protected function __construct(
        private readonly string $open,
        private readonly string $close,
    ) {
    }

    public function quoteTable(string $table): string
    {
        return $this->quoteSegment($table);
    }

    public function quoteColumn(string $column): string
    {
        return $this->quoteSegment($column);
    }

    public function quoteQualified(string $table, string $column): string
    {
        return $this->quoteSegment($table) . '.' . $this->quoteSegment($column);
    }

    public function escapeLike(string $value): string
    {
        return strtr($value, self::LIKE_ESCAPES);
    }

    public function likeStartsWith(string $value): string
    {
        return $this->escapeLike($value) . '%';
    }

    public function likeEndsWith(string $value): string
    {
        return '%' . $this->escapeLike($value);
    }

    public function likeContains(string $value): string
    {
        return '%' . $this->escapeLike($value) . '%';
    }

    public function likeEscapeClause(): string
    {
        return " ESCAPE '!'";
    }

    private function quoteSegment(string $segment): string
    {
        if ($segment === '') {
            throw UnsafeIdentifierException::forName($segment, 'empty identifier');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $segment) === 1) {
            throw UnsafeIdentifierException::forName($segment, 'contains control characters');
        }

        if (strlen($segment) > self::MAX_SEGMENT_LENGTH) {
            throw UnsafeIdentifierException::forName(
                $segment,
                sprintf('longer than %d characters', self::MAX_SEGMENT_LENGTH)
            );
        }

        return $this->open . str_replace($this->close, $this->close . $this->close, $segment) . $this->close;
    }
}
