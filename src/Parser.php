<?php

namespace Luany\Lte;

/*
 * LTE Parser
 *
 * Converts .lte source code into an Abstract Syntax Tree (AST).
 *
 * Tokens:
 *   {{ $var }}          → echo (HTML-escaped)
 *   {!! $var !!}        → raw_echo (unescaped)
 *   @directive(args)    → directive
 *   @php ... @endphp    → php_block
 *   {{-- comment --}}   → removed from AST
 *   plain text          → text
 *
 * Line tracking (Phase 5):
 *   Every node now carries a 'line' key with the 1-based source line number
 *   where that token starts. The Compiler uses this to embed PHP comments
 *   that allow the Engine to map runtime errors back to .lte source lines.
 */
class Parser
{
    /**
     * Directives that never take arguments. For these, whitespace followed by
     * '(' is plain text (e.g. `@endif (closing note)`), not an argument list.
     * `@empty` is included because inside @forelse it is argument-less.
     */
    private const NO_ARG_DIRECTIVES = [
        'else', 'endif', 'endunless', 'endforeach', 'endfor', 'endwhile',
        'empty', 'endforelse', 'endempty', 'endphp', 'csrf', 'auth', 'endauth', 'guest',
        'endguest', 'endsection', 'stop', 'show', 'endpush', 'endstyle',
        'endscript', 'styles', 'scripts', 'endslot', 'endcomponent',
        'endisset', 'endifempty', 'parent',
    ];

    /** Directives that need arguments and are also JSDoc tags. */
    private const JSDOC_TAGS = ['class', 'method', 'extends', 'yield', 'component', 'section'];

    /** @var \Closure(string): bool */
    private \Closure $isDirective;

    private Aliases $aliases;

    private string $source;
    private int    $position = 0;
    private int    $length   = 0;
    private int    $line     = 1;   // current 1-based line counter
    private int    $directiveEnd = -1; // offset just past the last parsed directive

    /**
     * @param (callable(string): bool)|null $isDirective  Decides whether `@name` is a
     *        directive. Defaults to the built-in directive set; the Engine passes
     *        Compiler::isDirective() so custom directives are recognised too.
     */
    public function __construct(?callable $isDirective = null, ?Aliases $aliases = null)
    {
        $this->setDirectiveResolver($isDirective);
        $this->aliases = $aliases ?? Aliases::none();
    }

    /** Directive aliases (e.g. Portuguese: `@se` → `@if`). */
    public function setAliases(Aliases $aliases): void
    {
        $this->aliases = $aliases;
    }

    /**
     * The directive a written name stands for: the name itself when it is a
     * directive (custom directives win over aliases), else the English
     * directive it aliases. Null when it is not a directive.
     */
    private function resolve(string $name): ?string
    {
        if (($this->isDirective)($name)) {
            return $name;
        }

        $english = $this->aliases->english($name);

        return $english !== null && ($this->isDirective)($english) ? $english : null;
    }

    /**
     * Replace the predicate that decides whether `@name` is a directive.
     *
     * @param (callable(string): bool)|null $isDirective
     */
    public function setDirectiveResolver(?callable $isDirective): void
    {
        $this->isDirective = $isDirective !== null
            ? \Closure::fromCallable($isDirective)
            : static fn (string $name): bool => in_array($name, Compiler::BUILTIN_DIRECTIVES, true);
    }

    /**
     * Parse LTE source into AST.
     *
     * @param  string  $source  Raw .lte template source
     * @return array<int, array<string, mixed>>  Array of AST nodes
     */
    public function parse(string $source): array
    {
        $this->source   = $source;
        $this->position = 0;
        $this->length   = strlen($source);
        $this->line     = 1;
        $this->directiveEnd = -1;

        $nodes = [];

        while ($this->position < $this->length) {
            $before = $this->position;
            $node   = $this->parseNext();
            if ($node !== null) {
                $node['column'] = $this->columnAt($before);
                $nodes[] = $node;
            }

            $this->assertProgress($before);
        }

        return $nodes;
    }

    // ── Token dispatch ─────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    private function parseNext(): ?array
    {
        if ($this->match('{{--')) return $this->parseComment();
        if ($this->match('{!!'))  return $this->parseRawEcho();
        if ($this->match('{{'))   return $this->parseEcho();
        if ($this->source[$this->position] === '@') {
            switch ($this->atKind()) {
                case 'escape_at':
                    return $this->parseEscapedAt();
                case 'escape_echo':
                    return $this->parseEscapedEcho();
                case 'directive':
                    $this->position++; // skip '@'
                    $node = $this->parseDirective();
                    $this->directiveEnd = $this->position;
                    return $node;
            }
        }
        return $this->parseText();
    }

    // ── Comment {{-- ... --}} ──────────────────────────────────────────────────

    private function parseComment(): null
    {
        $end = strpos($this->source, '--}}', $this->position);
        if ($end === false) {
            throw new TemplateSyntaxException(
                "Unclosed comment on line {$this->line}."
            );
        }

        // Advance line counter past the comment content
        $this->advanceLinesTo($end + 4);
        $this->position = $end + 4;

        return null; // Comments are not included in the AST
    }

    // ── Echo {{ $var }} ────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function parseEcho(): array
    {
        $startLine = $this->line;
        $end = $this->findClosing('}}');
        if ($end === null) {
            throw new TemplateSyntaxException(
                "Unclosed echo tag on line {$startLine}."
            );
        }

        $expression = ExpressionScanner::withoutComments(substr($this->source, $this->position, $end - $this->position));
        $this->advanceLinesTo($end + 2);
        $this->position = $end + 2;

        return ['type' => 'echo', 'expression' => $expression, 'line' => $startLine];
    }

    // ── Raw echo {!! $var !!} ──────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function parseRawEcho(): array
    {
        $startLine = $this->line;
        $end = $this->findClosing('!!}');
        if ($end === null) {
            throw new TemplateSyntaxException(
                "Unclosed raw echo tag on line {$startLine}."
            );
        }

        $expression = ExpressionScanner::withoutComments(substr($this->source, $this->position, $end - $this->position));
        $this->advanceLinesTo($end + 3);
        $this->position = $end + 3;

        return ['type' => 'raw_echo', 'expression' => $expression, 'line' => $startLine];
    }

    // ── Directive @name(...) ───────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function parseDirective(): array
    {
        $startLine = $this->line;

        // Read directive name: [a-zA-Z0-9_]+ (plus UTF-8 letters when aliases are on)
        $nameEnd        = $this->scanWord($this->position);
        $written        = substr($this->source, $this->position, $nameEnd - $this->position);
        $name           = $this->resolve($written) ?? $written;
        $this->position = $nameEnd;

        // @php block (without parentheses) — consume raw content until @endphp
        if ($name === 'php' && !$this->isInlinePhp()) {

            $end = strpos($this->source, '@endphp', $this->position);
            if ($end === false) {
                throw new TemplateSyntaxException(
                    "Unclosed @php block — missing @endphp (opened on line {$startLine})."
                );
            }

            $content = substr($this->source, $this->position, $end - $this->position);
            $this->advanceLinesTo($end + strlen('@endphp'));
            $this->position = $end + strlen('@endphp');

            return ['type' => 'php_block', 'content' => $content, 'line' => $startLine];
        }

        $args = null;
        if ($this->position < $this->length && $this->source[$this->position] === '(') {
            $args = $this->parseDirectiveArgs($startLine);
        } elseif (!in_array($name, self::NO_ARG_DIRECTIVES, true)) {
            // Allow horizontal whitespace between the name and '(' — `@if ($x)`.
            // Only consumed when an argument list actually follows.
            $peek = $this->position;
            while ($peek < $this->length && ($this->source[$peek] === ' ' || $this->source[$peek] === "\t")) {
                $peek++;
            }
            if ($peek > $this->position && $peek < $this->length && $this->source[$peek] === '(') {
                $this->position = $peek;
                $args = $this->parseDirectiveArgs($startLine);
            }
        }

        $node = ['type' => 'directive', 'name' => $name, 'args' => $args, 'line' => $startLine];
        if ($written !== $name) {
            $node['written'] = $written; // error messages show what the author typed
        }

        return $node;
    }

    /**
     * `@php($a = 1)` and `@php ($a = 1)` are one statement; `@php` opens a
     * block. With the space, a block may also start with a parenthesis: it is
     * one when its @endphp comes before the next @php.
     */
    private function isInlinePhp(): bool
    {
        $spaces = strspn($this->source, " \t", $this->position);
        if (($this->source[$this->position + $spaces] ?? '') !== '(') {
            return false;
        }
        if ($spaces === 0) {
            return true;
        }

        $end  = strpos($this->source, '@endphp', $this->position);
        $next = strpos($this->source, '@php', $this->position);

        return $end === false || ($next !== false && $next < $end);
    }

    private function parseDirectiveArgs(int $startLine): string
    {
        $start = $this->position + 1; // skip opening '('
        $end   = ExpressionScanner::find($this->source, $start, ')');

        if ($end === null) {
            throw new TemplateSyntaxException(
                "Unclosed directive arguments on line {$startLine}."
            );
        }

        $this->advanceLinesTo($end + 1);
        $this->position = $end + 1;

        return ExpressionScanner::withoutComments(substr($this->source, $start, $end - $start));
    }

    /**
     * Locate the closing delimiter of an echo, ignoring delimiters that appear
     * inside string literals or nested brackets (`{{ '}}' }}`). Falls back to
     * the first plain occurrence when the expression is not well-formed PHP
     * (e.g. an unbalanced quote), preserving the historical behaviour.
     */
    private function findClosing(string $delimiter): ?int
    {
        $end = ExpressionScanner::find($this->source, $this->position, $delimiter);
        if ($end !== null) {
            return $end;
        }

        $plain = strpos($this->source, $delimiter, $this->position);
        return $plain === false ? null : $plain;
    }

    // ── Escapes @@ and @{{ ... }} ──────────────────────────────────────────────

    /**
     * `@@name` → literal text `@name` (the name is consumed so it is never
     * parsed as a directive); a lone `@@` → `@`.
     *
     * @return array<string, mixed>
     */
    private function parseEscapedAt(): array
    {
        $startLine       = $this->line;
        $this->position += 2; // skip '@@'
        $nameEnd         = $this->scanWord($this->position);
        $text            = '@' . substr($this->source, $this->position, $nameEnd - $this->position);
        $this->position  = $nameEnd;

        return ['type' => 'text', 'content' => $text, 'line' => $startLine];
    }

    /**
     * `@{{ ... }}` → literal text `{{ ... }}` (for client-side frameworks).
     *
     * @return array<string, mixed>
     */
    private function parseEscapedEcho(): array
    {
        $startLine = $this->line;
        $start     = $this->position + 1; // keep the '{{'
        $end       = strpos($this->source, '}}', $start + 2);
        if ($end === false) {
            throw new TemplateSyntaxException("Unclosed escaped echo tag on line {$startLine}.");
        }

        $this->advanceLinesTo($end + 2);
        $this->position = $end + 2;

        return [
            'type'    => 'text',
            'content' => substr($this->source, $start, $end + 2 - $start),
            'line'    => $startLine,
        ];
    }

    // ── Plain text ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function parseText(): array
    {
        $startLine = $this->line;
        $start     = $this->position;

        while ($this->position < $this->length) {
            $char = $this->source[$this->position];

            // Stop at a real token start — but always consume at least one
            // character so that a lone '{!' or similar can never stall the parser.
            if ($this->position > $start && $this->isTokenStart()) {
                break;
            }

            if ($char === "\n") {
                $this->line++;
            }

            $this->position++;
        }

        $text = substr($this->source, $start, $this->position - $start);

        return ['type' => 'text', 'content' => $text, 'line' => $startLine];
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    /**
     * Safety net: every parse iteration must consume input. A parser that
     * stalls would otherwise spin forever and take the worker down.
     */
    /**
     * 1-based column of a byte offset (bytes, not characters).
     */
    private function columnAt(int $offset): int
    {
        $lineStart = $offset === 0 ? false : strrpos($this->source, "\n", $offset - $this->length - 1);
        return $offset - ($lineStart === false ? 0 : $lineStart + 1) + 1;
    }

    private function assertProgress(int $before): void
    {
        if ($this->position <= $before) {
            throw new TemplateSyntaxException(
                "LTE parser made no progress at offset {$before} (line {$this->line})."
            );
        }
    }

    private static function isClosingDirective(string $name): bool
    {
        return str_starts_with($name, 'end')
            || in_array($name, ['else', 'elseif', 'stop', 'show'], true);
    }

    private function isWordChar(string $char): bool
    {
        return $char !== '' && (ctype_alnum($char) || $char === '_'
            // UTF-8 bytes (accented letters) only count when aliases are on,
            // so plain English LTE parses exactly as before.
            || (!$this->aliases->isEmpty() && ord($char) >= 0x80));
    }

    /** Return the offset just past the run of word characters starting at $pos. */
    private function scanWord(int $pos): int
    {
        while ($pos < $this->length && $this->isWordChar($this->source[$pos])) {
            $pos++;
        }
        return $pos;
    }

    /**
     * Classify the '@' at the current position.
     *
     * Returns null when the '@' is plain text: when the name is not a known
     * directive (e.g. CSS `@media`), or when it follows a word character
     * (e.g. `dev@php.net`) — except for closing/branch directives such as
     * `@endsection` / `@else`, which may directly follow text.
     */
    private function atKind(): ?string
    {
        $pos = $this->position;

        // A word character right before '@' makes it text — unless that word is
        // the directive we just parsed (`@endpush@push`, `@endsection@style`).
        $afterWord = $pos > 0
            && $pos !== $this->directiveEnd
            && $this->isWordChar($this->source[$pos - 1]);

        $next = $this->source[$pos + 1] ?? '';
        if (!$afterWord && $next === '@') {
            return 'escape_at';
        }
        if (!$afterWord && $next === '{' && ($this->source[$pos + 2] ?? '') === '{') {
            return 'escape_echo';
        }

        $nameEnd = $this->scanWord($pos + 1);
        if ($nameEnd === $pos + 1) {
            return null;
        }

        $name = $this->resolve(substr($this->source, $pos + 1, $nameEnd - $pos - 1));
        if ($name === null) {
            return null;
        }

        // After a word character only closing/branch directives are honoured, so
        // `Hello@endsection` keeps working while `dev@php.net` / `me@if.com` stay text.
        if ($afterWord && !self::isClosingDirective($name)) {
            return null;
        }

        // JSDoc in a <script>: `/** @class Foo`, ` * @method bar`.
        if (in_array($name, self::JSDOC_TAGS, true)
            && ($this->source[$nameEnd + strspn($this->source, " \t", $nameEnd)] ?? '') !== '('
            && str_ends_with(rtrim(substr($this->source, max(0, $pos - 20), min(20, $pos)), " \t"), '*')) {
            return null;
        }

        return 'directive';
    }

    /**
     * Whether a token ({{, {!!, @) starts at the current position.
     * Must agree exactly with the dispatch in parseNext().
     */
    private function isTokenStart(): bool
    {
        $char = $this->source[$this->position];

        if ($char === '@') {
            return $this->atKind() !== null;
        }

        if ($char === '{') {
            return substr($this->source, $this->position, 2) === '{{'
                || substr($this->source, $this->position, 3) === '{!!';
        }

        return false;
    }

    /**
     * Check if the current position matches $pattern.
     * If it matches, advance position past it and return true.
     * Does NOT update line counter — callers that skip multi-line content
     * must call advanceLinesTo() explicitly.
     */
    private function match(string $pattern): bool
    {
        $len = strlen($pattern);
        if ($this->position + $len > $this->length) {
            return false;
        }

        if (substr($this->source, $this->position, $len) === $pattern) {
            $this->position += $len;
            return true;
        }

        return false;
    }

    /**
     * Count newlines in source between current position and $targetPos,
     * updating $this->line accordingly.
     *
     * Called before jumping $this->position forward by a large amount
     * (e.g. after strpos() finds a closing tag) so line tracking stays accurate.
     */
    private function advanceLinesTo(int $targetPos): void
    {
        $slice      = substr($this->source, $this->position, $targetPos - $this->position);
        $this->line += substr_count($slice, "\n");
    }
}