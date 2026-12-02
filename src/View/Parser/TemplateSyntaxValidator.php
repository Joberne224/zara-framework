<?php
declare(strict_types=1);

namespace Zara\View\Parser;

use Zara\View\Exceptions\TemplateSyntaxException;

/**
 * Detects malformed template tags before compilation, including unclosed
 * openers and orphaned closers that suggest a mistyped opener.
 *
 * This parser runs first so reported line numbers refer to the original
 * source. It never modifies the content; it returns it unchanged or throws
 * TemplateSyntaxException.
 *
 * Orphaned "%}" and "!!}" sequences are always reported because they are
 * unlikely to occur naturally in HTML, CSS, or JavaScript. Orphaned "}}"
 * sequences can occur in minified JSON or nested JavaScript objects, so they
 * are reported only when preceded nearby by a brace that resembles a tag
 * opener, and outside <script>/<style> blocks.
 *
 * Client-side template syntax using `{{ }}` outside script/style blocks can
 * still collide with this syntax. An explicit escape syntax may be added if
 * that use case is needed.
 *
 * Fix applied: the delimiter scan below validated that every {{ }}, {% %} and
 * {!! !!} tag is well-formed, but nothing checked that the *constructions*
 * built from {% %} tags pair up: an {% if %} without {% endif %}, an orphan
 * {% endfor %}, an {% else %} outside an if, or crossed nesting
 * ({% if %}{% for %}{% endif %}{% endfor %}) all compiled silently into
 * invalid PHP and surfaced only as a PHP parse error from the cached file —
 * mapped back to a template line by TemplateEngine::mapCacheLineToTemplateLine,
 * but with PHP's message instead of a structural one, and only at render
 * time rather than at compile time. Two members of the family already failed
 * loudly ({% endwith %} via ControlStructureParser's stack, {% block %} via
 * BlockParser::matchEndblock); this validator now enforces the same contract
 * for every construct, up front, with the original source line. The pairing
 * pass is a generalized BlockParser::matchEndblock(): a single stack-based
 * scan over {% %} tags, reusing the quote-aware findTagClose() so directives
 * quoted inside string literals (`{% if x == 'a {% if %} b' %}`) cannot
 * produce false positives. {% extends %} is positional, not structural, and
 * stays BlockParser's business: it is ignored here.
 */
final class TemplateSyntaxValidator implements ParserInterface
{
    /**
     * @var array<int, array{open: string, close: string, label: string}>
     */
    private const DELIMITERS = [
        ['open' => '{!!', 'close' => '!!}', 'label' => 'raw output {!! !!}'],
        ['open' => '{{',  'close' => '}}',  'label' => 'expression {{ }}'],
        ['open' => '{%',  'close' => '%}',  'label' => 'directive {% %}'],
    ];

    /** Maximum character distance for associating an orphaned "}}" with a nearby unmatched brace. */
    private const NEARBY_BRACE_WINDOW = 40;

    /**
     * Constructs that open a pairing scope, mapped to the directive that
     * closes it. Keys and values are matched case-insensitively (strtolower
     * before lookup) because the existing pipeline is case-sensitive on the
     * whole keyword but forgiving on its first letter ({% If %} compiles via
     * the parsers' \s*if patterns only in lowercase, so both cases must fail
     * identically here as well — which they do by not being in this table).
     *
     * @var array<string, string>
     */
    private const PAIRING = [
        'if' => 'endif',
        'for' => 'endfor',
        'with' => 'endwith',
        'block' => 'endblock',
    ];

    /**
     * @var array<int, array{construct: string, position: int, sawElse: bool}>
     */
    private array $pairingStack = [];

    public function parse(string $content): string
    {
        $length = strlen($content);
        $i = 0;
        $lastBrace = null;
        $htmlMode = 'text';
        $htmlQuote = null;
        $tagBuffer = '';
        $rawElement = null;
        $currentAttribute = null;

        while ($i < $length) {
            $opener = $this->matchOpenerAt($content, $i);

            if ($opener !== null) {
                $this->assertSafeTemplateContext(
                    $content,
                    $i,
                    $htmlMode,
                    $htmlQuote,
                    $tagBuffer,
                    $rawElement,
                    $currentAttribute,
                    $opener
                );

                $closePos = $this->findTagClose(
                    $content,
                    $i + strlen($opener['open']),
                    $opener['close']
                );

                if ($closePos === false) {
                    throw $this->syntaxError(
                        $content,
                        $i,
                        "Unclosed {$opener['label']} tag: '{$opener['open']}' has no matching '{$opener['close']}' later in the file."
                    );
                }

                $i = $closePos + strlen($opener['close']);
                $lastBrace = null;
                continue;
            }

            $closer = $this->matchOrphanCloserAt($content, $i);
            if ($closer !== null && $htmlMode === 'text' && $rawElement === null) {
                [$sequence, $label, $alwaysFlag] = $closer;

                $hasNearbyBrace = $lastBrace !== null
                    && ($i - $lastBrace) <= self::NEARBY_BRACE_WINDOW
                    && preg_match('/[\r\n]/', substr($content, $lastBrace, $i - $lastBrace)) !== 1;

                if ($alwaysFlag || $hasNearbyBrace) {
                    $errorPos = $hasNearbyBrace ? $lastBrace : $i;
                    throw $this->syntaxError(
                        $content,
                        $errorPos,
                        "Malformed {$label} tag: '{$sequence}' has no matching opener " .
                        "(a brace may be missing, or an invalid character may have replaced '{', '%' or '!')."
                    );
                }

                $i += strlen($sequence);
                continue;
            }

            if ($content[$i] === '{') {
                $lastBrace = $i;
            }

            $i += $this->advanceHtmlContext(
                $content,
                $i,
                $htmlMode,
                $htmlQuote,
                $tagBuffer,
                $rawElement,
                $currentAttribute
            );
            if ($htmlMode !== 'text' || $rawElement !== null) {
                $lastBrace = null;
            }
        }

        $this->validatePairing($content);

        return $content;
    }

    /**
     * Stack-based pairing scan over every {% %} directive tag.
     *
     * Runs after the delimiter scan, so every tag it sees is already known
     * to be well-formed and closed; an unclosed tag simply ends the scan
     * (the delimiter scan has already thrown for it). Tag bodies are located
     * with the quote-aware findTagClose(), so a directive written inside a
     * string literal of another directive's tag cannot masquerade as a real
     * one.
     */
    private function validatePairing(string $content): void
    {
        $this->pairingStack = [];
        $cursor = 0;

        while (($open = strpos($content, '{%', $cursor)) !== false) {
            $close = $this->findTagClose($content, $open + 2, '%}');
            if ($close === false) {
                // Already reported by the delimiter scan with the opener's
                // own line and context; nothing structural left to check.
                break;
            }

            $body = substr($content, $open + 2, $close - $open - 2);
            $cursor = $close + 2;

            if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)/', $body, $match) !== 1) {
                continue; // {% 123 %} and friends are not pairing constructs
            }
            $directive = strtolower($match[1]);

            $this->consumeDirective($content, $directive, $open);
        }

        if ($this->pairingStack === []) {
            return;
        }

        $unclosed = $this->pairingStack[0];
        $closer = self::PAIRING[$unclosed['construct']];
        throw $this->syntaxError(
            $content,
            $unclosed['position'],
            "Unmatched {% {$unclosed['construct']} %} tag: no corresponding {% {$closer} %} found later in the file."
        );
    }

    private function consumeDirective(string $content, string $directive, int $position): void
    {
        if (isset(self::PAIRING[$directive])) {
            $this->pairingStack[] = [
                'construct' => $directive,
                'position' => $position,
                'sawElse' => false,
            ];

            return;
        }

        if ($directive === 'endif' || $directive === 'endfor' || $directive === 'endwith' || $directive === 'endblock') {
            $this->assertCloses($content, $directive, $position);

            return;
        }

        if ($directive === 'elseif') {
            if ($this->topConstruct() !== 'if') {
                throw $this->syntaxError(
                    $content,
                    $position,
                    "Misplaced {% elseif %} tag: it must appear inside an open {% if %} block, after {% if %} or another {% elseif %}."
                );
            }
            if ($this->topSawElse()) {
                throw $this->syntaxError(
                    $content,
                    $position,
                    'Misplaced {% elseif %} tag: it cannot follow {% else %} in the same {% if %} block.'
                );
            }

            return;
        }

        if ($directive === 'else') {
            if ($this->topConstruct() !== 'if') {
                throw $this->syntaxError(
                    $content,
                    $position,
                    'Misplaced {% else %} tag: it must appear inside an open {% if %} block. Note that {% for %} has no {% else %} branch in this engine.'
                );
            }
            if ($this->topSawElse()) {
                throw $this->syntaxError(
                    $content,
                    $position,
                    'Misplaced {% else %} tag: an {% if %} block may contain only one {% else %}.'
                );
            }
            $this->markTopSawElse();

            return;
        }
    }

    /**
     * Asserts that an {% endX %} directive matches the innermost open
     * construct, so crossed nesting ({% if %}{% for %}{% endif %}{% endfor %})
     * fails at compile time with the offending tag's own line, rather than
     * compiling silently into invalid PHP.
     */
    private function assertCloses(string $content, string $directive, int $position): void
    {
        if ($this->pairingStack === []) {
            throw $this->syntaxError(
                $content,
                $position,
                "Orphan {% {$directive} %} tag: no open construct to close."
            );
        }

        $expectedOpener = array_search($directive, self::PAIRING, true);
        $top = $this->pairingStack[count($this->pairingStack) - 1];
        if ($top['construct'] !== $expectedOpener) {
            throw $this->syntaxError(
                $content,
                $position,
                sprintf(
                    'Mismatched {% %} tags: {% endif %}-style closer {% %s} found while the innermost open construct is a {% %s %} opened earlier in the file.',
                    $directive,
                    $top['construct']
                )
            );
        }

        array_pop($this->pairingStack);
    }

    private function topConstruct(): ?string
    {
        if ($this->pairingStack === []) {
            return null;
        }

        return $this->pairingStack[count($this->pairingStack) - 1]['construct'];
    }

    private function topSawElse(): bool
    {
        if ($this->pairingStack === []) {
            return false;
        }

        return $this->pairingStack[count($this->pairingStack) - 1]['sawElse'];
    }

    private function markTopSawElse(): void
    {
        $this->pairingStack[count($this->pairingStack) - 1]['sawElse'] = true;
    }

    private function assertSafeTemplateContext(
        string $content,
        int $position,
        string $htmlMode,
        ?string $htmlQuote,
        string $tagBuffer,
        ?string $rawElement,
        ?string $currentAttribute = null,
        ?array $opener = null
    ): void
    {
        if ($rawElement !== null) {
            throw $this->syntaxError($content, $position, 'Template tags are not allowed inside script or style elements.');
        }

        if ($htmlMode === 'comment') {
            throw $this->syntaxError($content, $position, 'Template tags are not allowed inside HTML comments.');
        }

        if ($htmlMode !== 'tag') {
            return;
        }

        // Check if we're currently inside an event-handler or style attribute value
        if ($currentAttribute !== null && $htmlQuote !== null) {
            if (preg_match('/^on[a-z0-9_-]+$/i', $currentAttribute) || $currentAttribute === 'style') {
                throw $this->syntaxError($content, $position, 'Dynamic output is not allowed in event-handler or style attributes.');
            }
        }

        // Template directives ({% ... %}) are allowed even outside quoted attributes
        // as they are used for structural control like {% if %}checked{% endif %}
        // But template expressions ({{ ... }}) must be in quoted attribute values
        if ($opener !== null && $opener['open'] === '{') {
            // This is a {{ }} expression, not a {% %} directive
            if ($htmlQuote === null) {
                throw $this->syntaxError(
                    $content,
                    $position,
                    'Dynamic output inside an HTML tag must be placed in a quoted attribute value.'
                );
            }
        }
    }

    private function findTagClose(string $content, int $start, string $closingDelimiter): int|false
    {
        $length = strlen($content);
        $quote = null;

        for ($i = $start; $i < $length; $i++) {
            $char = $content[$i];

            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if (substr($content, $i, 2) === '/*'
                || substr($content, $i, 2) === '//'
                || $char === '#') {
                throw $this->syntaxError($content, $i, 'Comments are not allowed inside template tags.');
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;
                continue;
            }

            if (substr($content, $i, strlen($closingDelimiter)) === $closingDelimiter) {
                return $i;
            }
        }

        return false;
    }

    /**
     * Advances the lightweight HTML context tracker by one or more bytes.
     *
     * This is intentionally a single pass: each byte advances the HTML mode
     * without rescanning a huge prefix for every template expression.
     */
    private function advanceHtmlContext(
        string $content,
        int $position,
        string &$mode,
        ?string &$quote,
        string &$tagBuffer,
        ?string &$rawElement,
        ?string &$currentAttribute = null
    ): int {
        if ($mode === 'comment') {
            if (substr($content, $position, 3) === '-->') {
                $mode = 'text';
                return 3;
            }
            return 1;
        }

        if ($mode === 'text') {
            if (substr($content, $position, 4) === '<!--') {
                $mode = 'comment';
                return 4;
            }

            if ($content[$position] === '<' && $this->startsHtmlTag($content, $position)) {
                $mode = 'tag';
                $quote = null;
                $tagBuffer = '';
                $currentAttribute = null;
                return 1;
            }

            return 1;
        }

        if ($mode !== 'tag') {
            return 1;
        }

        $char = $content[$position];
        if ($quote !== null) {
            if ($char === $quote) {
                $quote = null;
                $currentAttribute = null;
            }
            $tagBuffer .= $char;
            return 1;
        }

        if ($char === '"' || $char === "'") {
            $quote = $char;
            $tagBuffer .= $char;
            return 1;
        }

        if ($char !== '>') {
            $tagBuffer .= $char;
            // Track current attribute name when we see attribute= pattern
            if ($currentAttribute === null && preg_match('/\b([a-z0-9_-]+)\s*=$/i', $tagBuffer, $m)) {
                $currentAttribute = strtolower($m[1]);
            }
            return 1;
        }

        if (preg_match('/^\s*\/?\s*([A-Za-z][A-Za-z0-9:-]*)\b/', $tagBuffer, $match)) {
            $tagName = strtolower($match[1]);
            $isClosing = preg_match('/^\s*\//', $tagBuffer) === 1;
            if (!$isClosing && in_array($tagName, ['script', 'style'], true)) {
                $rawElement = $tagName;
            } elseif ($isClosing && $tagName === $rawElement) {
                $rawElement = null;
            }
        }

        $tagBuffer = '';
        $mode = 'text';
        $currentAttribute = null;
        return 1;
    }

    private function startsHtmlTag(string $content, int $position): bool
    {
        $tail = substr($content, $position, 16);

        return preg_match('/^<(?:\/?[A-Za-z]|!--|\?)/', $tail) === 1;
    }

    /**
     * @return array{open: string, close: string, label: string}|null
     */
    private function matchOpenerAt(string $content, int $pos): ?array
    {
        foreach (self::DELIMITERS as $delimiter) {
            if (substr($content, $pos, strlen($delimiter['open'])) === $delimiter['open']) {
                return $delimiter;
            }
        }
        return null;
    }

    /**
     * @return array{0: string, 1: string, 2: bool}|null [sequence, label, always report]
     */
    private function matchOrphanCloserAt(string $content, int $pos): ?array
    {
        if (substr($content, $pos, 3) === '!!}') {
            return ['!!}', 'raw output {!! !!}', true];
        }
        if (substr($content, $pos, 2) === '%}') {
            return ['%}', 'directive {% %}', true];
        }
        if (substr($content, $pos, 2) === '}}') {
            return ['}}', 'expression {{ }}', false];
        }
        return null;
    }

    private function syntaxError(string $content, int $position, string $message): TemplateSyntaxException
    {
        preg_match_all('/\r\n|\r|\n/', substr($content, 0, $position), $lineBreaks);
        $line    = count($lineBreaks[0]) + 1;
        $start   = max(0, $position - 20);
        $length  = min(50, strlen($content) - $start);
        $snippet = trim((string) preg_replace('/\s+/', ' ', substr($content, $start, $length)));

        return new TemplateSyntaxException(
            "{$message} Context: '{$snippet}'",
            $line
        );
    }
}
