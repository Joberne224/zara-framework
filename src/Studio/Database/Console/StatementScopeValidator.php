<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

/**
 * Detects statements in the Query Manager that reach outside the connected
 * database: `USE`/`ATTACH` switches, database-level DDL, and schema-qualified
 * references to other databases on the server (`other_db.table`,
 * `` `other_db`.`t`.`c` ``, function calls such as `other_db.fn()`).
 *
 * Studio's SQL console deliberately executes arbitrary single statements with
 * the connected account's privileges. Accounts used by Studio frequently hold
 * server-wide grants, so without scope validation a single statement silently
 * reads or writes data in databases the operator never connected to. The
 * database-admin section owns cross-database provisioning with its own
 * confirmations; the console does not re-implement it.
 *
 * The analysis is comment- and string-aware: destructive references hidden in
 * comments or string literals cannot trigger a rejection, and identifiers
 * wrapped in backticks (or ANSI double quotes) are still resolved, so
 * `` `other_db`.`t` `` is caught too. Only one statement is analysed: callers
 * must reject multiple statements beforehand.
 *
 * Known database names come from the live server catalogue, so a two-part
 * reference like `n.title` (column `title` of alias `n`) is never mistaken for
 * a cross-database reference unless `n` really is a database. When the
 * catalogue cannot be read, only the keyword rules (USE/ATTACH, database DDL)
 * apply, and the caller decides whether to refuse defensively.
 *
 * Supported drivers: mysql, postgres, sqlite.
 */
final class StatementScopeValidator
{
    /** Databases that only ever expose server metadata to Studio, never user tables. */
    public const META_DATABASES = ['information_schema', 'performance_schema', 'mysql', 'sys'];

    public function __construct() {}

    /**
     * Analyse a single SQL statement against the connected database.
     *
     * @param string $sql A single SQL statement (no trailing semicolon required)
     * @param string $driver database driver (mysql, postgres, sqlite)
     * @param string $currentDatabase the database the Studio connection opened
     * @param list<string> $knownDatabases database names that exist on the server
     */
    public function analyze(
        string $sql,
        string $driver,
        string $currentDatabase,
        array $knownDatabases = [],
    ): StatementScopeAssessment {
        $driver = strtolower(trim($driver));
        $scan = $this->stripStringsAndComments($sql, $driver);

        $keyword = $this->firstKeyword($scan);
        if ($keyword === null) {
            return StatementScopeAssessment::allowed();
        }

        $reason = $this->keywordViolation($keyword, $scan, $driver, $currentDatabase);
        if ($reason !== null) {
            return StatementScopeAssessment::violation($reason);
        }

        $others = $this->otherDatabases($currentDatabase, $knownDatabases);
        if ($others === []) {
            return StatementScopeAssessment::allowed();
        }

        $foreign = $this->foreignReference($scan, $others);
        if ($foreign !== null) {
            return StatementScopeAssessment::violation(sprintf(
                'This statement references database "%s" while the active connection points to "%s". '
                . 'The Query Manager only executes statements scoped to the connected database; '
                . 'use Database Administration to manage another database.',
                $foreign,
                $currentDatabase === '' ? '(unknown)' : $currentDatabase,
            ));
        }

        return StatementScopeAssessment::allowed();
    }

    /** @return list<string> known databases minus the current one, lowercase-keyed originals */
    private function otherDatabases(string $currentDatabase, array $knownDatabases): array
    {
        $others = [];
        foreach ($knownDatabases as $name) {
            $name = (string) $name;
            if ($name === '') {
                continue;
            }
            if (strcasecmp($name, $currentDatabase) === 0) {
                continue;
            }
            // Metadata catalogues are always readable from any connection:
            // SHOW DATABASES lists them, and querying information_schema is a
            // routine, in-scope console operation. Treating them as foreign
            // databases would reject every legitimate catalogue query.
            if (in_array(strtolower($name), self::META_DATABASES, true)) {
                continue;
            }
            $others[strtolower($name)] = $name;
        }

        return $others;
    }

    private function keywordViolation(
        string $keyword,
        string $scan,
        string $driver,
        string $currentDatabase,
    ): ?string {
        // Schema switches: MySQL `USE`, SQLite `ATTACH [DATABASE]`.
        if ($keyword === 'USE') {
            return 'The active database cannot be changed by an SQL statement; reconnect Studio to work with another database.';
        }
        if ($keyword === 'ATTACH') {
            return 'Attaching a database is not allowed: the Query Manager only executes statements scoped to the connected database.';
        }

        // Database-level DDL is owned by the database-admin section.
        if (in_array($keyword, ['CREATE', 'DROP', 'ALTER'], true)) {
            if ($this->nextKeyword($scan, $keyword) === 'DATABASE'
                || $this->nextKeyword($scan, $keyword) === 'SCHEMA') {
                return sprintf(
                    '"%s DATABASE" cannot be executed from the Query Manager; use Database Administration.',
                    $keyword,
                );
            }
        }

        // MySQL `DELIMITER` and friends are client commands, not SQL.
        if ($driver === 'sqlite' && $keyword === 'DETACH') {
            return 'Detaching a database is not allowed: the Query Manager only executes statements scoped to the connected database.';
        }

        unset($currentDatabase);
        return null;
    }

    private function firstKeyword(string $scan): ?string
    {
        if (preg_match('/^\\s*([A-Za-z_][A-Za-z0-9_]*)/', $scan, $match) !== 1) {
            return null;
        }

        return strtoupper($match[1]);
    }

    /** @return string|null the keyword following $first, or null */
    private function nextKeyword(string $scan, string $first): ?string
    {
        if (preg_match('/^\\s*([A-Za-z_]+)\\s+([A-Za-z_]+)/i', $scan, $match) !== 1) {
            return null;
        }
        if (strcasecmp($match[1], $first) !== 0) {
            return null;
        }

        return strtoupper($match[2]);
    }

    /**
     * Scan the stripped statement for a qualified identifier whose first
     * segment is another database on the server.
     */
    private function foreignReference(string $scan, array $others): ?string
    {
        if (preg_match_all(
            '/([A-Za-z_][A-Za-z0-9_$]*)\\s*\\.\\s*(?:([A-Za-z_][A-Za-z0-9_$]*)|[A-Za-z_])/i',
            $scan,
            $matches,
            PREG_SET_ORDER,
        ) !== 1 && $matches === []) {
            return null;
        }

        foreach ($matches as $match) {
            $segment = strtolower($match[1]);
            if (isset($others[$segment])) {
                return $others[$segment];
            }
        }

        return null;
    }

    /**
     * Replace comments and string literals with spaces while PRESERVING the
     * content of delimited identifiers (backticks; ANSI double quotes) so that
     * quoted cross-database references remain scannable.
     */
    private function stripStringsAndComments(string $sql, string $driver): string
    {
        $length = strlen($sql);
        $out = '';
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($driver === 'mysql' && $char === '#') {
                $newline = strpos($sql, "\n", $i + 1);
                $out .= ' ';
                $i = $newline === false ? $length : $newline + 1;
                continue;
            }

            if ($char === '-' && $next === '-') {
                $nextChar = $sql[$i + 2] ?? '';
                // MySQL requires whitespace/control after -- (or end of input)
                if ($driver !== 'mysql' || $nextChar === '' || ord($nextChar) <= 32 || ord($nextChar) === 127) {
                    $newline = strpos($sql, "\n", $i + 2);
                    $out .= ' ';
                    $i = $newline === false ? $length : $newline + 1;
                    continue;
                }
            }

            if ($char === '/' && $next === '*') {
                $close = strpos($sql, '*/', $i + 2);
                $out .= str_repeat(' ', $close === false ? $length - $i : ($close + 2 - $i));
                $i = $close === false ? $length : $close + 2;
                continue;
            }

            if ($driver === 'postgres' && $char === '$'
                && preg_match('/\\G\\$(?:[A-Za-z_][A-Za-z0-9_]*)?\\$/', $sql, $tag, 0, $i) === 1) {
                $tagEnd = strpos($sql, $tag[0], $i + strlen($tag[0]));
                $out .= str_repeat(' ', $tagEnd === false ? $length - $i : ($tagEnd + strlen($tag[0]) - $i));
                $i = $tagEnd === false ? $length : $tagEnd + strlen($tag[0]);
                continue;
            }

            // String literals: blank entirely.
            if ($char === "'" || ($char === '"' && $driver !== 'postgres') || ($char === '[' && $driver === 'sqlite')) {
                $closing = $char === '[' ? ']' : $char;
                $backslashEscapes = $driver === 'mysql'
                    || ($driver === 'postgres' && $char === "'" && $this->isPostgresEscapeString($sql, $i));
                $end = $this->skipQuoted($sql, $i, $backslashEscapes ? null : $backslashEscapes, $closing);
                $out .= str_repeat(' ', $end - $i + 1);
                $i = $end + 1;
                continue;
            }

            // Postgres string literals ("..." only under standard_conforming_strings
            // are strings; E'...' covers escapes; treat double quotes as identifiers).
            if ($driver === 'postgres' && $char === "'"
                && $this->isPostgresEscapeString($sql, $i)) {
                $end = $this->skipQuoted($sql, $i, true, "'");
                $out .= str_repeat(' ', $end - $i + 1);
                $i = $end + 1;
                continue;
            }

            // Delimited identifiers: keep content, drop delimiters.
            if ($char === '`' || ($char === '[' && $driver !== 'sqlite')) {
                $closing = $char === '[' ? ']' : $char;
                $end = $this->skipQuoted($sql, $i, false, $closing);
                $out .= ' ' . substr($sql, $i + 1, max(0, $end - $i - 1)) . ' ';
                $i = $end + 1;
                continue;
            }

            if ($char === '"' && $driver === 'postgres') {
                $end = $this->skipQuoted($sql, $i, false, '"');
                $out .= ' ' . substr($sql, $i + 1, max(0, $end - $i - 1)) . ' ';
                $i = $end + 1;
                continue;
            }

            $out .= $char;
            $i++;
        }

        return $out;
    }

    private function isPostgresEscapeString(string $sql, int $quotePosition): bool
    {
        if ($quotePosition === 0 || strtolower($sql[$quotePosition - 1]) !== 'e') {
            return false;
        }

        $beforePrefix = $sql[$quotePosition - 2] ?? '';

        return $beforePrefix === '' || preg_match('/[A-Za-z0-9_]/', $beforePrefix) !== 1;
    }

    /**
     * Return the index of the closing delimiter (honouring doubling and, when
     * $backslashEscapes, backslash quoting), or the last index on overflow.
     */
    private function skipQuoted(string $sql, int $start, ?bool $backslashEscapes, string $closing): int
    {
        $length = strlen($sql);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($backslashEscapes === true && $sql[$i] === '\\') {
                $i++;
                continue;
            }
            if ($sql[$i] !== $closing) {
                continue;
            }
            if (($sql[$i + 1] ?? '') === $closing) {
                $i++;
                continue;
            }

            return $i;
        }

        return $length - 1;
    }
}
