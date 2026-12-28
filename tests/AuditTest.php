<?php

namespace Luany\Lte\Tests;

use Luany\Lte\Engine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** One test per defect found by the audit of 2026-12-28. */
class AuditTest extends TestCase
{
    private string $dir;
    private Engine $engine;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lte-audit-' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/views', 0755, true);
        $this->engine = new Engine($this->dir . '/views', $this->dir . '/cache');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $partials
     */
    private function render(string $view, array $data = [], array $partials = []): string
    {
        foreach (['main' => $view] + $partials as $name => $source) {
            file_put_contents("{$this->dir}/views/{$name}.lte", $source);
        }
        return $this->engine->render('main', $data);
    }

    public function test_variables_named_like_the_engine_parameters(): void
    {
        $this->assertSame('[/docs] [mine] [d] [e]', $this->render('[{{ $path }}] [{{ $sourcePath }}] [{{ $data }}] [{{ $e }}]', ['path' => '/docs', 'sourcePath' => 'mine', 'data' => 'd', 'e' => 'e']));
        $this->assertSame('[]', $this->render('[{{ $sourcePath }}]'));
        $icon = ['icon' => '<path d="{{ $path }}"/>'];
        $this->assertSame('<path d="M0"/>', trim($this->render("@component('icon', ['path' => 'M0'])@endcomponent", [], $icon)));
        $this->assertSame('<path d="M0"/>', $this->render("@include('icon', ['path' => 'M0'])", [], $icon));
    }

    /** @return array<string, array{string, bool}> */
    public static function jsonPlaces(): array
    {
        return [
            'double quotes'         => ['<div data-u="@json($u)"></div>', true],
            'inside an expression'  => ['<div class="a" x-data="{ items: @json($u) }"></div>', true],
            'after an echo'         => ['<div id="{{ 1 }}" data-u = "@json($u, JSON_PRETTY_PRINT)"></div>', true],
            'in a branch'           => ['<div @if(true) data-u="@json($u)" @else data-u="" @endif></div>', true],
            'in an else branch'     => ['@if(false)<div x="1@else<div data-u="@json($u)"@endif></div>', true],
            'after a script'        => ['<script>if (a<b && c=="</div>") { d="x</script><p data-u="@json($u)"></p>', true],
            'after a comment'       => ['<!-- <a href=" --><p data-u="@json($u)"></p>', true],
            'single quotes'         => ["<div data-u='@json(\$u)'></div>", false],
            'script'                => ['<p title="x">"</p><script type="module">const a = "=\"", u = @json($u);</script>', false],
            'script directive'      => ["@script\nif (i<n ) x = \"\"; y=\"\"; const u = @json(\$u);\n@endscript\n@scripts", false],
            'text'                  => ['a < b = "@json($u)', false],
        ];
    }

    #[DataProvider('jsonPlaces')]
    public function test_json_quotes_follow_the_place(string $view, bool $escaped): void
    {
        $value = ['n' => ' onmouseover=alert(1) x='];
        $html  = $this->render($view, ['u' => $value]);
        $this->assertSame($escaped, str_contains($html, '&quot;n&quot;'), $html);
        $this->assertSame(!$escaped, str_contains($html, '"n"'), $html);
    }

    public function test_json_in_an_attribute_reads_back(): void
    {
        $value = ['n' => '" onmouseover=\'alert(1)\' <b>&amp; é'];
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $this->render('<div data-u="@json($u)"></div>', ['u' => $value]));
        $div = $document->getElementsByTagName('div')->item(0);
        $this->assertNotNull($div);
        $this->assertSame(1, $div->attributes->length);
        $this->assertSame($value, json_decode($div->getAttribute('data-u'), true));
    }

    public function test_json_never_prints_nothing(): void
    {
        $this->assertSame("a = \"Jos\u{FFFD}\";", $this->render('a = @json($a);', ['a' => "Jos\xe9"]));
        $this->expectExceptionMessage('Inf and NaN');
        $this->render('a = @json($a);', ['a' => NAN]);
    }

    public function test_xml_declaration(): void
    {
        $xml = "<?xml version=\"1.0\"?>\n<?xml-stylesheet href=\"a\"?>\n<urlset/><?xml\n v?>";
        $this->assertSame($xml, $this->render($xml));

        // PHP_INI_PERDIR: only a new process can turn short tags on.
        $script = 'require $argv[1]; echo (new Luany\Lte\Engine($argv[2], $argv[3]))->render("main");';
        $out    = shell_exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'xdebug.mode=off', '-r', $script, '--', dirname(__DIR__) . '/vendor/autoload.php', $this->dir . '/views', $this->dir . '/cache'])));
        $this->assertSame($xml, $out);
    }

    public function test_comments_in_arguments(): void
    {
        $partial = ['p' => '{{ $a }}{{ $b }}'];
        $this->assertSame('12', $this->render("@include('p', [\n 'a' => 1, // don't (\n 'b' => 2, # it's\n])", [], $partial));
        $this->assertSame('yes', $this->render("@if(\$a /* :) it's */)yes@endif", ['a' => 1]));
        $this->assertSame('yes', $this->render("@if(\$a // why\n)yes@endif", ['a' => 1]));
        $this->assertSame("1 it's http://x # // 5", $this->render("{{ \$a /* }} */ }} it's {{ 'http://x' }} {{ '# //' }} {{ 10 / 2 }}", ['a' => 1]));
    }

    public function test_a_cache_cleared_during_the_render_is_rebuilt(): void
    {
        $partial = ['p' => 'partial'];
        $view    = "@php(array_map('unlink', glob(\$dir . '/cache/*.php')))@include('p')";
        $this->assertSame('partial', $this->render($view, ['dir' => $this->dir], $partial));

        // The file disappears after the check: with and without a handler that throws.
        $evaluate = new \ReflectionMethod(Engine::class, 'evaluate');
        foreach ([null, static fn (int $no, string $message, string $file, int $line) => throw new \ErrorException($message, 0, $no, $file, $line)] as $handler) {
            set_error_handler($handler ?? static fn (): bool => true);
            try {
                $this->assertSame('partial', $evaluate->invoke($this->engine, $this->dir . '/cache/gone.php', [], $this->dir . '/views/p.lte'));
            } finally {
                restore_error_handler();
            }
            unlink($this->dir . '/cache/gone.php');
        }
    }

    public function test_inline_php_with_a_space(): void
    {
        $this->assertSame(' A1', $this->render('@php ($a = 1) A{{ $a }}'));
        $this->assertSame(' <b>x</b>  12', $this->render('@php ($a = 1) <b>x</b> @php $b=2; @endphp {{ $a }}{{ $b }}'));
        $this->assertSame(' 3', $this->render('@php ($a = 1) + ($c = 3); @endphp {{ $c }}'));
    }

    public function test_nested_and_repeated_assets(): void
    {
        $html = $this->render("@script(module)\nouter1();\n@include('p')\nouter2();\n@endscript\n@scripts", [], ['p' => "@script\ninner();\n@endscript@style\n.a{}\n@endstyle"]);
        $this->assertStringContainsString("<script>\ninner();\n</script>", $html);
        $this->assertMatchesRegularExpression('/<script type="module">\s*outer1\(\);\s*outer2\(\);\s*<\/script>/', $html);

        $html = $this->render("@script\na();\n@endscript @script(module)\na();\n@endscript @script\na();\n@endscript @scripts");
        $this->assertSame(2, substr_count($html, 'a();'));
    }

    public function test_compiled_file_follows_the_time_of_the_source(): void
    {
        $source = $this->dir . '/views/main.lte';
        $needs  = new \ReflectionMethod(Engine::class, 'needsRecompile');
        $cached = new \ReflectionMethod(Engine::class, 'getCachedPath');
        foreach ([time() + 3600, time() - 3600] as $time) {
            file_put_contents($source, "v{$time}");
            touch($source, $time);
            clearstatcache();
            $this->assertSame("v{$time}", $this->engine->render('main'), 'an older file is noticed too');
            clearstatcache();
            $this->assertFalse($needs->invoke($this->engine, $source, $cached->invoke($this->engine, $source)));
        }
    }

    public function test_forelse_accepts_what_foreach_accepts(): void
    {
        $this->assertSame('[1]', $this->render("@forelse(\$i AS \$x)[{{ \$x }}]@empty none @endforelse", ['i' => [1]]));
        $this->assertSame('[0=1]', $this->render("@forelse(\$i\n as \$k\t=> \$x)[{{ \$k }}={{ \$x }}]@empty none @endforelse", ['i' => [1]]));
        $this->assertSame('[ as ]', $this->render("@forelse([' as '] as \$x)[{{ \$x }}]@empty none @endforelse"));
    }

    public function test_jsdoc_is_text(): void
    {
        $js = "<script>/** @class Foo\n * @method bar\n * @extends {Bar} */</script>";
        $this->assertSame($js, $this->render($js));
        $this->expectExceptionMessage('@class requires arguments');
        $this->render('<div @class>');
    }
}
