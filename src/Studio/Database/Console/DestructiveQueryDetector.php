<?php

declare(strict_types=1);

namespace Zara\Studio\Database\Console;

/**
 * Detects destructive SQL operations in a single statement.
 *
 * The analysis is comment-aware: SQL comments (line comments and hash comments,
 * block comments, and PostgreSQL dollar-quoted strings) and string literals are
 * stripped before the statement keyword is identified, so a destructive clause
 * hidden inside a comment cannot bypass detection.
 *
 * Only one statement is analysed: callers must reject multiple statements
 * beforehand (see {@see DatabaseConsoleInterface::hasMultipleStatements}).
 *
 * Supported drivers: mysql, postgres, sqlite. Driver differences (comment
 * styles, dollar quotes) are taken into account.
 */
final class DestructiveQueryDetector
{
    private const READ_ONLY_KEYWORDS = [
        'SELECT' => true,
        'SHOW' => true,
        'DESCRIBE' => true,
        'DESC' => true,
        'EXPLAIN' => true,
        'PRAGMA' => true,
        'VALUES' => true,
        'TABLE' => true,
        'WITH' => true,
    ];

    private const DESTRUCTIVE_KEYWORDS = [
        'INSERT' => true,
        'UPDATE' => true,
        'DELETE' => true,
        'TRUNCATE' => true,
        'DROP' => true,
        'ALTER' => true,
        'CREATE' => true,
    ];

    private const CRITICAL_KEYWORDS = [
        'TRUNCATE' => true,
        'DROP' => true,
    ];

    /** @param list<string> $keywords Keywords that introduce a droppable object */
    private const DROP_OBJECT_KEYWORDS = ['TABLE', 'DATABASE', 'VIEW', 'INDEX', 'SCHEMA', 'COLUMN', 'PROCEDURE', 'FUNCTION', 'TRIGGER'];

    public function __construct() {}

    /**
     * Analyse a single SQL statement.
     *
     * @param string $sql A single SQL statement (no trailing semicolon required)
     * @param string $driver Database driver (mysql, postgres, sqlite)
     * @return DestructiveQueryAssessment
     */
    public function analyze(string $sql, string $driver): DestructiveQueryAssessment
    {
        $driver = strtolower(trim($driver));
        $scan = $this->stripCommentsAndStrings($sql, $driver);

        if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)/', $scan, $match) !== 1) {
            return $this->assess('OTHER', DestructiveQueryAssessment::RISK_HIGH, null, '', false, true, false,
                'Impossible d’identifier l’opération SQL : confirmation requise.');
        }

        $keyword = strtoupper($match[1]);
        if ($keyword === 'WITH') {
            $keyword = $this->keywordAfterWith($scan);
        }

        // Read-only statements never require confirmation.
        if (isset(self::READ_ONLY_KEYWORDS[$keyword])) {
            $description = $this->readOnlyDescription($keyword);
            return $this->assess($keyword, DestructiveQueryAssessment::RISK_NONE, null, '', false, false, false, $description);
        }

        if (!isset(self::DESTRUCTIVE_KEYWORDS[$keyword])) {
            return $this->assess($keyword, DestructiveQueryAssessment::RISK_HIGH, null, '', false, true, false,
                sprintf('Opération SQL "%s" potentiellement modificatrice : confirmation requise.', $keyword));
        }

        return $this->assessDestructive($keyword, $scan, $sql, $driver);
    }

    /**
     * @return array{operation: string, risk: string, targetObject: ?string, targetKind: string, hasWhere: bool, requiresConfirmation: bool, requiresReinforcedConfirmation: bool, description: string}
     */
    private function assessDestructive(string $keyword, string $scan, string $originalSql, string $driver): DestructiveQueryAssessment
    {
        switch ($keyword) {
            case 'DELETE':
                return $this->assessDelete($scan, $driver);
            case 'UPDATE':
                return $this->assessUpdate($scan);
            case 'INSERT':
                return $this->assessInsert($scan);
            case 'TRUNCATE':
                return $this->assessTruncate($scan);
            case 'DROP':
                return $this->assessDrop($scan);
            case 'ALTER':
                return $this->assessAlter($scan);
            case 'CREATE':
                return $this->assessCreate($scan);
            default:
                return $this->assess($keyword, DestructiveQueryAssessment::RISK_HIGH, null, '', false, true, false,
                    sprintf('Opération "%s" modifie des données ou la structure : confirmation requise.', $keyword));
        }
    }

    private function assessDelete(string $scan, string $driver): DestructiveQueryAssessment
    {
        $target = $this->extractTargetObject($scan, 'DELETE', $driver);
        $hasWhere = $this->hasKeyword($scan, 'WHERE');

        if (!$hasWhere) {
            return $this->assess('DELETE', DestructiveQueryAssessment::RISK_CRITICAL, $target, 'table',
                false, true, true,
                sprintf('SUPPRESSION SANS CONDITION WHERE sur la table %s : toutes les lignes seront supprimées de manière irréversible.',
                    $target !== null ? $this->quote($target) : 'ciblée'));
        }

        return $this->assess('DELETE', DestructiveQueryAssessment::RISK_HIGH, $target, 'table',
            true, true, false,
            sprintf('Suppression de lignes sur la table %s.', $target !== null ? $this->quote($target) : 'ciblée'));
    }

    private function assessUpdate(string $scan): DestructiveQueryAssessment
    {
        $target = $this->extractTargetObject($scan, 'UPDATE', 'mysql');
        $hasWhere = $this->hasKeyword($scan, 'WHERE');

        if (!$hasWhere) {
            return $this->assess('UPDATE', DestructiveQueryAssessment::RISK_CRITICAL, $target, 'table',
                false, true, true,
                sprintf('MISE À JOUR SANS CONDITION WHERE sur la table %s : toutes les lignes seront modifiées.',
                    $target !== null ? $this->quote($target) : 'ciblée'));
        }

        return $this->assess('UPDATE', DestructiveQueryAssessment::RISK_HIGH, $target, 'table',
            true, true, false,
            sprintf('Mise à jour de lignes sur la table %s.', $target !== null ? $this->quote($target) : 'ciblée'));
    }

    private function assessInsert(string $scan): DestructiveQueryAssessment
    {
        $target = $this->extractTargetObject($scan, 'INSERT', 'mysql');
        return $this->assess('INSERT', DestructiveQueryAssessment::RISK_LOW, $target, 'table',
            false, true, false,
            sprintf('Insertion de données dans la table %s.', $target !== null ? $this->quote($target) : 'ciblée'));
    }

    private function assessTruncate(string $scan): DestructiveQueryAssessment
    {
        $target = $this->extractTargetObject($scan, 'TRUNCATE', 'mysql');
        return $this->assess('TRUNCATE', DestructiveQueryAssessment::RISK_CRITICAL, $target, 'table',
            false, true, true,
            sprintf('VIDAGE COMPLET DE LA TABLE %s : toutes les données seront supprimées de manière irréversible.',
                $target !== null ? $this->quote($target) : 'ciblée'));
    }

    private function assessDrop(string $scan): DestructiveQueryAssessment
    {
        $objectKind = $this->extractDropObjectKind($scan);
        $target = $this->extractTargetObject($scan, 'DROP', 'mysql');
        $critical = in_array($objectKind, ['TABLE', 'DATABASE', 'SCHEMA'], true);

        if ($critical) {
            return $this->assess('DROP', DestructiveQueryAssessment::RISK_CRITICAL, $target, strtolower($objectKind),
                false, true, true,
                sprintf('SUPPRESSION DE L’OBJET %s %s : cette opération est irréversible.',
                    strtoupper($objectKind), $target !== null ? $this->quote($target) : 'ciblé'));
        }

        return $this->assess('DROP', DestructiveQueryAssessment::RISK_HIGH, $target, strtolower($objectKind),
            false, true, false,
            sprintf('Suppression de l’objet %s %s.', strtoupper($objectKind), $target !== null ? $this->quote($target) : 'ciblé'));
    }

    private function assessAlter(string $scan): DestructiveQueryAssessment
    {
        $target = $this->extractTargetObject($scan, 'ALTER', 'mysql');
        return $this->assess('ALTER', DestructiveQueryAssessment::RISK_HIGH, $target, 'table',
            false, true, false,
            sprintf('Modification de la structure de la table %s.', $target !== null ? $this->quote($target) : 'ciblée'));
    }

    private function assessCreate(string $scan): DestructiveQueryAssessment
    {
        $target = $this->extractTargetObject($scan, 'CREATE', 'mysql');
        return $this->assess('CREATE', DestructiveQueryAssessment::RISK_LOW, $target, 'object',
            false, true, false,
            sprintf('Création d’un objet de base de données %s.', $target !== null ? $this->quote($target) : 'ciblé'));
    }

    private function assess(string $operation, string $risk, ?string $targetObject, string $targetKind, bool $hasWhere,
                            bool $requiresConfirmation, bool $requiresReinforced, string $description): DestructiveQueryAssessment
    {
        return new DestructiveQueryAssessment(
            operation: $operation,
            risk: $risk,
            targetObject: $targetObject,
            targetKind: $targetKind,
            hasWhere: $hasWhere,
            requiresConfirmation: $requiresConfirmation,
            requiresReinforcedConfirmation: $requiresReinforced,
            description: $description,
        );
    }

    private function readOnlyDescription(string $keyword): string
    {
        return match ($keyword) {
            'SELECT' => 'Lecture de données (SELECT) : aucune confirmation requise.',
            'SHOW' => 'Affichage d’informations serveur : aucune confirmation requise.',
            'DESCRIBE', 'DESC' => 'Description d’un objet : aucune confirmation requise.',
            'EXPLAIN' => 'Analyse d’un plan d’exécution : aucune confirmation requise.',
            'PRAGMA' => 'Requête SQLite PRAGMA : aucune confirmation requise.',
            'VALUES' => 'Lecture de valeurs : aucune confirmation requise.',
            'TABLE' => 'Lecture d’une table : aucune confirmation requise.',
            'WITH' => 'Requête avec CTE : aucune confirmation requise.',
            default => 'Lecture de données : aucune confirmation requise.',
        };
    }

    private function keywordAfterWith(string $scan): string
    {
        $depth = 0;
        $length = strlen($scan);

        for ($i = 0; $i < $length; $i++) {
            if ($scan[$i] === '(') {
                $depth++;
                continue;
            }
            if ($scan[$i] !== ')' || $depth === 0) {
                continue;
            }

            $depth--;
            if ($depth === 0
                && preg_match('/\G\s*([A-Za-z_][A-Za-z0-9_]*)/', $scan, $nextKeyword, 0, $i + 1) === 1
                && in_array(strtoupper($nextKeyword[1]), ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE'], true)
            ) {
                return strtoupper($nextKeyword[1]);
            }
        }

        return 'WITH';
    }

    /**
     * Return true if the given keyword appears as a SQL keyword in the scanned statement.
     */
    private function hasKeyword(string $scan, string $keyword): bool
    {
        return preg_match('/\b' . preg_quote($keyword, '/') . '\b/i', $scan) === 1;
    }

    /**
     * Extract the object name immediately following a clause keyword.
     *
     * Examples:
     *  DELETE FROM users   -> users
     *  UPDATE users SET    -> users
     *  INSERT INTO users   -> users
     *  DROP TABLE users    -> users
     *  ALTER TABLE users   -> users
     *  TRUNCATE users      -> users
     */
    private function extractTargetObject(string $scan, string $keyword, string $driver): ?string
    {
        $pattern = '/\b' . preg_quote($keyword, '/') . '\s+(?:FROM\s+|INTO\s+|TABLE\s+|DATABASE\s+)?([A-Za-z_][A-Za-z0-9_]*)/i';
        if (preg_match($pattern, $scan, $match) === 1) {
            return $match[1];
        }

        // Fallback: first identifier after the keyword.
        if (preg_match('/\b' . preg_quote($keyword, '/') . '\s+([A-Za-z_][A-Za-z0-9_]*)/i', $scan, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    private function extractDropObjectKind(string $scan): string
    {
        foreach (self::DROP_OBJECT_KEYWORDS as $kind) {
            if ($this->hasKeyword($scan, $kind)) {
                return $kind;
            }
        }
        return 'OBJECT';
    }

    /**
     * Produce a "scan" copy of the SQL where comments and string literals are
     * replaced with spaces, so comment-hidden destructive clauses are detected.
     */
    private function stripCommentsAndStrings(string $sql, string $driver): string
    {
        $length = strlen($sql);
        $out = '';
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            // MySQL hash comment
            if ($driver === 'mysql' && $char === '#') {
                $newline = strpos($sql, "\n", $i + 1);
                $out .= ' ';
                $i = $newline === false ? $length : $newline + 1;
                continue;
            }

            // Line comment --
            if ($char === '-' && $next === '-') {
                $newline = strpos($sql, "\n", $i + 2);
                $out .= ' ';
                $i = $newline === false ? $length : $newline + 1;
                continue;
            }

            // Block comment /* */
            if ($char === '/' && $next === '*') {
                $close = strpos($sql, '*/', $i + 2);
                $out .= str_repeat(' ', $close === false ? $length - $i : ($close + 2 - $i));
                $i = $close === false ? $length : $close + 2;
                continue;
            }

            // PostgreSQL dollar-quoted string $$...$$ or $tag$...$tag$
            if ($driver === 'postgres' && $char === '$'
                && preg_match('/\G\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $tag, 0, $i) === 1) {
                $tagEnd = strpos($sql, $tag[0], $i + strlen($tag[0]));
                $out .= str_repeat(' ', $tagEnd === false ? $length - $i : ($tagEnd + strlen($tag[0]) - $i));
                $i = $tagEnd === false ? $length : $tagEnd + strlen($tag[0]);
                continue;
            }

            // Quoted strings / identifiers
            if ($char === "'" || $char === '"' || $char === '`' || $char === '[') {
                $backslashEscapes = $driver === 'mysql'
                    || ($driver === 'postgres' && $char === "'" && $this->isPostgresEscapeString($sql, $i));
                $closing = $char === '[' ? ']' : $char;
                $end = $this->skipQuotedValue($sql, $i, $char, $backslashEscapes);
                $out .= str_repeat(' ', $end - $i + 1);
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

    private function skipQuotedValue(string $sql, int $start, string $opening, bool $backslashEscapes): int
    {
        $closing = $opening === '[' ? ']' : $opening;
        $length = strlen($sql);
        for ($i = $start + 1; $i < $length; $i++) {
            if ($backslashEscapes && $sql[$i] === '\\') {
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
        return $length;
    }

    private function quote(string $value): string
    {
        return sprintf('"%s"', str_replace('"', '""', $value));
    }
}
