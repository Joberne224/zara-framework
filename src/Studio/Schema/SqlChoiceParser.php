<?php

declare(strict_types=1);

namespace Zara\Studio\Schema;

/** Parses the quoted string lists emitted by Zara's schema grammars. */
final class SqlChoiceParser
{
    /**
     * @return list<string>
     */
    public static function fromInCheck(string $definition, string $column): array
    {
        $quotedColumn = '(?:"' . preg_quote($column, '/') . '"|`' . preg_quote($column, '/') . '`|'
            . preg_quote($column, '/') . ')';
        $literalList = "\\(\\s*((?:'(?:''|[^'])*'\\s*,\\s*)*'(?:''|[^'])*')\\s*\\)";
        $pattern = '/CHECK\\s*\\(\\s*' . $quotedColumn . '\\s+IN\\s*' . $literalList . '/i';

        if (preg_match($pattern, $definition, $matches) !== 1) {
            return [];
        }

        return self::parseLiterals($matches[1]);
    }

    /**
     * @return list<string>
     */
    public static function fromSetTrigger(string $definition): array
    {
        $literalList = "\\(\\s*((?:'(?:''|[^'])*'\\s*,\\s*)*'(?:''|[^'])*')\\s*\\)";
        if (preg_match('/value\\s+NOT\\s+IN\\s*' . $literalList . '\\s*\\)\\s*THEN/i', $definition, $matches) !== 1) {
            return [];
        }

        return self::parseLiterals($matches[1]);
    }

    /** @return list<string> */
    private static function parseLiterals(string $source): array
    {
        if (preg_match_all("/'((?:''|[^'])*)'/", $source, $matches) === false) {
            return [];
        }

        return array_map(
            static fn(string $value): string => str_replace("''", "'", $value),
            $matches[1],
        );
    }

    private function __construct()
    {
    }
}
