<?php

declare(strict_types=1);

namespace Zara\Studio\Editing;

use Zara\Database\DatabaseInterface;
use Zara\Studio\Exception\InvalidBrowseRequestException;
use Zara\Studio\Performance\ImportPerformanceTracker;

/** Parses and executes a reviewed, development-only SQL seed script. */
final class SqlScriptImporter
{
    public const MAX_STATEMENTS = 100;

    /** @return list<string> */
    public function parse(string $source, string $driver): array
    {
        $statements = [];
        $start = 0;
        $length = strlen($source);

        for ($i = 0; $i < $length; $i++) {
            $char = $source[$i];
            $next = $source[$i + 1] ?? '';
            if ($this->startsLineComment($source, $i, $driver) || ($driver === 'mysql' && $char === '#')) {
                $newline = strpos($source, "\n", $i + ($char === '#' ? 1 : 2));
                $i = $newline === false ? $length : $newline;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $end = $this->skipBlockComment($source, $i);
                if ($end >= $length) {
                    throw InvalidBrowseRequestException::create('The SQL script contains an unterminated block comment.');
                }
                $i = $end;
                continue;
            }
            if ($driver === 'postgres' && $char === '$'
                && preg_match('/\G\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/', $source, $tag, 0, $i) === 1) {
                $end = strpos($source, $tag[0], $i + strlen($tag[0]));
                if ($end === false) {
                    throw InvalidBrowseRequestException::create('The SQL script contains an unterminated PostgreSQL dollar-quoted value.');
                }
                $i = $end + strlen($tag[0]) - 1;
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`' || $char === '[') {
                $backslashEscapes = $driver === 'mysql'
                    || ($driver === 'postgres' && $char === "'" && $this->isPostgresEscapeString($source, $i));
                $end = $this->skipQuotedValue($source, $i, $char, $backslashEscapes);
                if ($end >= $length) {
                    throw InvalidBrowseRequestException::create('The SQL script contains an unterminated quoted value.');
                }
                $i = $end;
                continue;
            }
            if ($char === ';') {
                $statement = trim(substr($source, $start, $i - $start));
                if ($this->hasExecutableSql($statement)) {
                    $statements[] = $statement;
                    $this->assertStatementLimit(count($statements));
                }
                $start = $i + 1;
            }
        }

        $tail = trim(substr($source, $start));
        if ($this->hasExecutableSql($tail)) {
            $statements[] = $tail;
            $this->assertStatementLimit(count($statements));
        }
        if ($statements === []) {
            throw InvalidBrowseRequestException::create('The SQL script contains no executable statements.');
        }

        foreach ($statements as $statement) {
            $keyword = $this->keyword($statement);
            if (in_array($keyword, ['DELIMITER', 'SOURCE', 'BEGIN', 'START', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'COPY', 'LOAD', 'VACUUM'], true)
                || preg_match('/\A\s*(?:CREATE|DROP)\s+DATABASE\b/i', $statement) === 1
                || preg_match('/\A\s*(?:CREATE|DROP)\s+INDEX\s+CONCURRENTLY\b/i', $statement) === 1) {
                throw InvalidBrowseRequestException::create(sprintf('SQL statement type "%s" is not supported in an import script.', $keyword));
            }
            if (!in_array($keyword, [
                'INSERT', 'REPLACE', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'TRUNCATE',
                'SET', 'SELECT', 'WITH', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'PRAGMA', 'VALUES',
                'GRANT', 'REVOKE', 'COMMENT', 'ANALYZE', 'USE', 'DO',
            ], true)) {
                throw InvalidBrowseRequestException::create(sprintf('SQL statement type "%s" is not supported in an import script.', $keyword ?: 'unknown'));
            }
        }

        return $statements;
    }

    public function looksLikeSql(string $source): bool
    {
        $source = ltrim($source, "\xEF\xBB\xBF \t\r\n");
        $source = preg_replace('/\A(?:\s|--[^\r\n]*(?:\R|\z)|#[^\r\n]*(?:\R|\z)|\/\*[\s\S]*?\*\/)+/', '', $source) ?? $source;

        return preg_match('/\A\s*(?:INSERT|UPDATE|DELETE|REPLACE|SELECT|WITH|CREATE|ALTER|DROP|TRUNCATE|GRANT|REVOKE|BEGIN|COMMIT|ROLLBACK|VACUUM|PRAGMA|SET|USE|SHOW|DESCRIBE|EXPLAIN|CALL|EXEC|EXECUTE|START|SAVEPOINT|LOCK|UNLOCK|ANALYZE|DELIMITER|SOURCE)(?=\s|;)/i', $source) === 1;
    }

    /** @param list<string> $statements @return list<array{type:string,preview:string,requiresPermission:bool}> */
    public function describe(array $statements): array
    {
        return array_map(function (string $statement): array {
            $type = $this->keyword($statement);
            $preview = preg_replace('/\s+/', ' ', trim($statement)) ?? trim($statement);
            if (strlen($preview) > 220) {
                $preview = substr($preview, 0, 217) . '…';
            }

            return [
                'type' => $type,
                'preview' => $preview,
                'requiresPermission' => $this->statementRequiresPermission($type, $statement),
            ];
        }, $statements);
    }

    /** @param list<string> $statements @return array{statements:int,affectedRows:int,returnedRows:int} */
    public function execute(DatabaseInterface $database, array $statements, int &$completedStatements, ?ImportPerformanceTracker $performance = null): array
    {
        $performance ??= new ImportPerformanceTracker();
        $performance->statements(count($statements), 0, 0);
        // A closure (not an arrow function) so $completedStatements is captured
        // by reference all the way to the inner transaction body: the caller's
        // "stopped after N statements" reporting depends on it.
        $result = $performance->transaction(
            'Single transaction (atomic all-or-nothing)',
            1,
            function () use ($database, $statements, &$completedStatements): array {
                return $database->transaction(function () use ($database, $statements, &$completedStatements): array {
                    $affectedRows = 0;
                    $returnedRows = 0;
                    foreach ($statements as $statement) {
                        if ($this->isReadOnly($this->keyword($statement), $statement)) {
                            $returnedRows += count($database->query($statement));
                            $completedStatements++;
                            continue;
                        }
                        $affectedRows += $database->execute($statement);
                        $completedStatements++;
                    }

                    return ['statements' => count($statements), 'affectedRows' => $affectedRows, 'returnedRows' => $returnedRows];
                });
            },
        );
        $performance->statements($result['statements'], $result['affectedRows'], $result['returnedRows']);

        return $result;
    }

    /** @param list<string> $statements */
    public function needsDestructivePermission(array $statements): bool
    {
        foreach ($statements as $statement) {
            $type = $this->keyword($statement);
            if ($this->statementRequiresPermission($type, $statement)) {
                return true;
            }
        }

        return false;
    }

    private function isReadOnly(string $type, string $statement): bool
    {
        if ($type === 'SELECT') {
            return preg_match('/\\bINTO\\b/i', $statement) !== 1;
        }

        return in_array($type, ['SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'VALUES'], true);
    }

    private function statementRequiresPermission(string $type, string $statement): bool
    {
        if ($type === 'INSERT') {
            return preg_match('/\bON\s+DUPLICATE\s+KEY\s+UPDATE\b|\bON\s+CONFLICT\b[\s\S]*?\bDO\s+UPDATE\b/i', $statement) === 1;
        }

        return !$this->isReadOnly($type, $statement);
    }

    private function keyword(string $statement): string
    {
        $statement = preg_replace('/\A(?:\s|--[^\r\n]*(?:\R|\z)|#[^\r\n]*(?:\R|\z)|\/\*[\s\S]*?\*\/)+/', '', $statement) ?? $statement;
        preg_match('/\A([A-Za-z]+)/', ltrim($statement), $match);

        return strtoupper($match[1] ?? '');
    }

    private function hasExecutableSql(string $statement): bool
    {
        return $this->keyword($statement) !== '';
    }

    private function startsLineComment(string $sql, int $position, string $driver): bool
    {
        if (substr($sql, $position, 2) !== '--') return false;
        if ($driver !== 'mysql') return true;
        $next = $sql[$position + 2] ?? '';
        return $next === '' || ord($next) <= 32 || ord($next) === 127;
    }

    private function skipBlockComment(string $sql, int $start): int
    {
        $depth = 1;
        $length = strlen($sql);
        for ($i = $start + 2; $i < $length - 1; $i++) {
            if ($sql[$i] === '/' && $sql[$i + 1] === '*') { $depth++; $i++; }
            elseif ($sql[$i] === '*' && $sql[$i + 1] === '/') { $depth--; $i++; if ($depth === 0) return $i; }
        }
        return $length;
    }

    private function skipQuotedValue(string $sql, int $start, string $opening, bool $backslashEscapes): int
    {
        $closing = $opening === '[' ? ']' : $opening;
        $length = strlen($sql);
        for ($i = $start + 1; $i < $length; $i++) {
            if ($backslashEscapes && $sql[$i] === '\\') { $i++; continue; }
            if ($sql[$i] !== $closing) continue;
            if (($sql[$i + 1] ?? '') === $closing) { $i++; continue; }
            return $i;
        }
        return $length;
    }

    private function isPostgresEscapeString(string $sql, int $quotePosition): bool
    {
        if ($quotePosition === 0 || strtolower($sql[$quotePosition - 1]) !== 'e') return false;
        $beforePrefix = $sql[$quotePosition - 2] ?? '';
        return $beforePrefix === '' || preg_match('/[A-Za-z0-9_]/', $beforePrefix) !== 1;
    }

    private function assertStatementLimit(int $count): void
    {
        if ($count > self::MAX_STATEMENTS) {
            throw InvalidBrowseRequestException::create(sprintf('SQL imports are limited to %d statements.', self::MAX_STATEMENTS));
        }
    }
}
