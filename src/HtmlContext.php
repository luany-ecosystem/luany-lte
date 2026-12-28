<?php

namespace Luany\Lte;

/**
 * Follows the literal HTML of a template, to know whether a directive sits
 * inside a double-quoted attribute: `<div data-user="@json($user)">`.
 *
 * It only reads what the template author wrote, never rendered values, and
 * knows enough HTML for that question: tags, quoted values, comments and the
 * content of <script> and <style>, where quotes mean something else.
 *
 * @internal
 */
final class HtmlContext
{
    private const TEXT = 0;
    private const TAG = 1;
    private const DOUBLE = 2;
    private const SINGLE = 3;
    private const COMMENT = 4;
    private const RAW = 5;

    private int $state = self::TEXT;
    private string $tag = '';

    /** @var list<array{int, string}> state where each open block started */
    private array $blocks = [];

    public function inDoubleQuotes(): bool
    {
        return $this->state === self::DOUBLE;
    }

    /** A block with branches: @else starts where @if did. */
    public function open(): void
    {
        $this->blocks[] = [$this->state, $this->tag];
    }

    public function branch(): void
    {
        $top = array_key_last($this->blocks);
        if ($top !== null) {
            [$this->state, $this->tag] = $this->blocks[$top];
        }
    }

    public function close(): void
    {
        array_pop($this->blocks);
    }

    /** @script / @style blocks hold JavaScript or CSS, not HTML. */
    public function enterRaw(): void
    {
        $this->open();
        [$this->state, $this->tag] = [self::RAW, ''];
    }

    public function leaveRaw(): void
    {
        $this->branch();
        $this->close();
    }

    public function text(string $html): void
    {
        $offset = 0;
        $length = strlen($html);

        while ($offset < $length) {
            switch ($this->state) {
                case self::TEXT:
                    if (preg_match('/<!--|<\/?([A-Za-z][A-Za-z0-9:-]*)(?=[\s\/>]|$)/', $html, $m, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                        return;
                    }
                    $offset      = $m[0][1] + strlen($m[0][0]);
                    $this->state = $m[0][0] === '<!--' ? self::COMMENT : self::TAG;
                    $this->tag   = str_starts_with($m[0][0], '</') ? '' : strtolower($m[1][0] ?? '');
                    break;

                case self::TAG:
                    if (preg_match('/>|=\s*(["\'])/', $html, $m, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                        return;
                    }
                    $offset = $m[0][1] + strlen($m[0][0]);
                    if (isset($m[1])) {
                        $this->state = $m[1][0] === '"' ? self::DOUBLE : self::SINGLE;
                    } else {
                        $this->state = in_array($this->tag, ['script', 'style', 'textarea', 'title'], true) ? self::RAW : self::TEXT;
                    }
                    break;

                case self::RAW:
                    if ($this->tag === '' || !$this->skipTo('</' . $this->tag, $html, $offset)) {
                        return;
                    }
                    [$this->state, $this->tag] = [self::TAG, ''];
                    break;

                default:
                    $end = [self::DOUBLE => '"', self::SINGLE => "'", self::COMMENT => '-->'][$this->state];
                    if (!$this->skipTo($end, $html, $offset)) {
                        return;
                    }
                    $this->state = $this->state === self::COMMENT ? self::TEXT : self::TAG;
            }
        }
    }

    private function skipTo(string $needle, string $html, int &$offset): bool
    {
        $at = stripos($html, $needle, $offset);
        if ($at === false) {
            return false;
        }
        $offset = $at + strlen($needle);

        return true;
    }
}
