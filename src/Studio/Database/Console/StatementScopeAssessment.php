<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

/**
 * Result of a database-scope analysis performed by {@see StatementScopeValidator}.
 *
 * Mirrors {@see DestructiveQueryAssessment}: the analysis answers one question
 * ("does this statement reach outside the connected database?") and carries a
 * human-readable reason the caller can surface verbatim.
 */
final class StatementScopeAssessment
{
    public function __construct(
        private readonly bool $violatesScope,
        private readonly string $reason,
    ) {
    }

    public static function allowed(): self
    {
        return new self(false, '');
    }

    public static function violation(string $reason): self
    {
        return new self(true, $reason);
    }

    public function violatesScope(): bool
    {
        return $this->violatesScope;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
