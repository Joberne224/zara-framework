<?php

declare(strict_types=1);

namespace Zara\Studio\Browsing;

use Zara\Studio\Schema\Dto\ColumnInfo;
use Zara\Studio\Schema\Dto\LogicalType;

/**
 * Turns a raw engine value into something safe to embed in the page:
 * - NULL renders as a distinct "(NULL)" marker, never as an empty cell
 *   (an empty string must stay visibly different from NULL);
 * - binary columns are selected as LENGTH(col), rendered "[binary N bytes]";
 * - integers beyond JS's exact range (2^53) and huge decimals are plain
 *   strings, never JSON numbers;
 * - long text is folded to one grid line and opened in place, so a value is
 *   readable without leaving the row.
 */
final class ValueRenderer
{
    /** Beyond this many characters a cell is folded. */
    private const FOLD_AT = 160;

    /** Ceiling on what a fold puts on the page; the edit form keeps the whole value. */
    private const FOLD_MAX = 20000;

    /** @return array{html: string, kind: string, long: bool} */
    public function render(mixed $value, ColumnInfo $column): array
    {
        if ($value === null) {
            return ['html' => '<span class="studio-null">(NULL)</span>', 'kind' => 'null', 'long' => false];
        }

        if ($column->isBinary()) {
            $bytes = (int) $value;

            return ['html' => sprintf('<span class="studio-binary">[binary %d bytes]</span>', $bytes), 'kind' => 'binary', 'long' => false];
        }

        if (is_string($value) && $value === '') {
            return ['html' => '<span class="studio-empty" title="empty string">&#8203;</span>', 'kind' => 'empty', 'long' => false];
        }

        $text = $column->logicalType === LogicalType::Json
            ? $this->prettyJson($value)
            : $this->stringify($value, $column);

        if (mb_strlen($text) <= self::FOLD_AT) {
            return ['html' => htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), 'kind' => 'value', 'long' => false];
        }

        return ['html' => $this->fold($text), 'kind' => 'long', 'long' => true];
    }

    private function fold(string $text): string
    {
        $length = mb_strlen($text);
        $visible = $length > self::FOLD_MAX
            ? htmlspecialchars(mb_substr($text, 0, self::FOLD_MAX), ENT_QUOTES, 'UTF-8')
                . sprintf('<span class="studio-truncated"> … %s more characters; the full value is available in the form</span>', number_format($length - self::FOLD_MAX, 0, '.', ','))
            : htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

        return sprintf(
            '<details class="studio-fold" title="Click to expand"><summary><span class="studio-fold-count">%s</span>%s</summary><pre>%s</pre></details>',
            number_format($length, 0, '.', ',') . ' chars',
            htmlspecialchars(mb_substr($text, 0, 240), ENT_QUOTES, 'UTF-8'),
            $visible
        );
    }

    /** Raw text for edit-form field values (no truncation, no markers). */
    public function formValue(mixed $value, ColumnInfo $column): string
    {
        if ($value === null) {
            return '';
        }

        if ($column->isBinary()) {
            // Binary values are never round-tripped through the form.
            return '';
        }

        return $this->stringify($value, $column);
    }

    private function stringify(mixed $value, ColumnInfo $column): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            if ($column->logicalType === LogicalType::Bool) {
                return $value === 1 ? 'true' : ($value === 0 ? 'false' : (string) $value);
            }

            return (string) $value;
        }

        if (is_float($value)) {
            return (string) $value;
        }

        return (string) $value;
    }

    private function prettyJson(mixed $value): string
    {
        if (!is_string($value)) {
            return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: (string) $value;
        }
        $decoded = json_decode($value, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $value;
        }

        return json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $value;
    }
}
