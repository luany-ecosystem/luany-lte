<?php

namespace Luany\Lte;

/*
 * LTE AssetStack
 *
 * Manages inline styles and scripts defined inside .lte views/components.
 * Accumulates them during render and outputs at the correct place in the layout.
 *
 * Usage in templates:
 *
 *   @style                          — open inline style block
 *     .card { padding: 1rem; }
 *   @endstyle
 *
 *   @script(module)                 — open inline script block
 *                                     (options: module, defer, async)
 *     document.querySelector('.card').addEventListener('click', fn);
 *   @endscript
 *
 *   @styles                         — render all accumulated styles (use in <head>)
 *   @scripts                        — render all accumulated scripts (use before </body>)
 *
 * Deduplication:
 *   If the same component is @include'd multiple times, its styles/scripts
 *   are only rendered once — deduplication is automatic via content hash.
 *
 * Separation of concerns:
 *   AssetStack → inline resource semantics
 *   SectionStack → layout semantics
 *   These two never interact.
 */
class AssetStack
{
    /** @var array<int, array{content: string, options: array<string, mixed>}> */
    private static array $styles  = [];
    /** @var array<int, array{content: string, options: array<string, mixed>}> */
    private static array $scripts = [];

    /** @var array<string, bool> */
    private static array $styleHashes  = [];
    /** @var array<string, bool> */
    private static array $scriptHashes = [];

    /** @var list<array{type: string, options: array<int|string, mixed>}> blocks being captured, innermost last */
    private static array $capturing = [];

    // ── Reset ─────────────────────────────────────────────────────────────────

    /**
     * Called by Engine at the start of every root render.
     * Guarantees zero state leakage between requests.
     */
    public static function reset(): void
    {
        self::$styles         = [];
        self::$scripts        = [];
        self::$styleHashes    = [];
        self::$scriptHashes   = [];
        self::$capturing      = [];
    }

    // ── Style ─────────────────────────────────────────────────────────────────

    /**
     * Begin capturing an inline style block.
     *
     * @param array<string, mixed> $options  Supported: ['scoped'] — reserved for v0.3
     */
    public static function startStyle(array $options = []): void
    {
        self::$capturing[] = ['type' => 'style', 'options' => $options];
        ob_start();
    }

    /**
     * End capturing. Stores the block if not already seen with the same
     * options (deduplication).
     */
    public static function endStyle(): void
    {
        $options = self::finish('style');
        if ($options === null) {
            return;
        }

        $content = (string) ob_get_clean();
        $hash    = md5(serialize([$options, $content]));

        if (!isset(self::$styleHashes[$hash])) {
            self::$styleHashes[$hash] = true;
            self::$styles[] = ['content' => trim($content), 'options' => $options];
        }
    }

    // ── Script ────────────────────────────────────────────────────────────────

    /**
     * Begin capturing an inline script block.
     *
     * @param array<string, mixed> $options  'module' → type="module" (deferred, scoped);
     *                                        'defer' / 'async' are emitted as attributes
     *                                        (browsers apply them to inline scripts only
     *                                        together with type="module").
     */
    public static function startScript(array $options = []): void
    {
        self::$capturing[] = ['type' => 'script', 'options' => $options];
        ob_start();
    }

    /**
     * End capturing. Stores the block if not already seen with the same
     * options (deduplication).
     */
    public static function endScript(): void
    {
        $options = self::finish('script');
        if ($options === null) {
            return;
        }

        $content = (string) ob_get_clean();
        $hash    = md5(serialize([$options, $content]));

        if (!isset(self::$scriptHashes[$hash])) {
            self::$scriptHashes[$hash] = true;
            self::$scripts[] = ['content' => trim($content), 'options' => $options];
        }
    }

    /**
     * Close the innermost block when it is of this type; null when it is not.
     * Blocks nest when a component with its own @script is included in one.
     *
     * @return array<int|string, mixed>|null
     */
    private static function finish(string $type): ?array
    {
        $top = array_key_last(self::$capturing);
        if ($top === null || self::$capturing[$top]['type'] !== $type) {
            return null;
        }
        $options = self::$capturing[$top]['options'];
        array_pop(self::$capturing);

        return $options;
    }

    // ── Render ────────────────────────────────────────────────────────────────

    /**
     * Render all accumulated <style> blocks.
     * Place @styles inside <head> in your layout.
     */
    public static function renderStyles(): string
    {
        if (empty(self::$styles)) {
            return '';
        }

        $output = '';
        foreach (self::$styles as $style) {
            $output .= "<style>\n{$style['content']}\n</style>\n";
        }

        return $output;
    }

    /**
     * Render all accumulated <script> blocks.
     * Place @scripts before </body> in your layout.
     */
    public static function renderScripts(): string
    {
        if (empty(self::$scripts)) {
            return '';
        }

        $output = '';
        foreach (self::$scripts as $script) {
            $output .= '<script' . self::scriptAttributes($script['options']) . ">\n{$script['content']}\n</script>\n";
        }

        return $output;
    }

    /** @param array<int|string, mixed> $options */
    private static function scriptAttributes(array $options): string
    {
        $attributes = '';
        if (in_array('module', $options, true)) {
            $attributes .= ' type="module"';
        }
        foreach (['defer', 'async'] as $flag) {
            if (in_array($flag, $options, true)) {
                $attributes .= ' ' . $flag;
            }
        }
        return $attributes;
    }

    // ── Introspection (for testing) ───────────────────────────────────────────

    public static function getStyleCount(): int
    {
        return count(self::$styles);
    }

    public static function getScriptCount(): int
    {
        return count(self::$scripts);
    }
}