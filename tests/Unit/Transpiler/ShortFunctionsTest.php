<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;

describe('Transpiler: Short Functions (function ... => expr;)', function () {
    test('1. lowers named functions, methods, traits, enums, return-by-ref, generics, mutates, and arrow-callable return types with exact 1:1 lines', function () {
        $tphp = <<<'TPHP'
<?php

namespace ShortFnDemo;

function add(positive-int $a, positive-int $b): int => $a + $b;

function identity<T>(T $value): T => $value;

function makeFormatter(): (int) => string => fn (int $n): string => (string) $n;

class Box<T>(public T $item)
{
    /** @var array<int, string> */
    private array $labels = ['a', 'b'];

    public function get(): T => $this->item;

    public function &labels(): array => $this->labels;

    public function withItem<U>(U $next): Box<U> mutates Box<T> => new self<U>($next);

    public function noSpace(): int =>42;

    public function withComment(): int => // compute result
        10 + 20 // trailing comment
    ;

    public function describe(): string => match (true) {
        $this->item instanceof \Stringable => (string) $this->item,
        default => 'other',
    };
}

trait Doubler
{
    public function twice(int $n): int => $n * 2;
}

enum Color: string
{
    case Red = 'red';
    case Blue = 'blue';

    public function hex(): string => match ($this) {
        self::Red => '#ff0000',
        self::Blue => '#0000ff',
    };
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/ShortFn.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('function add(int $a, int $b): int { return $a + $b; }')
            ->and($php)->toContain('function identity(mixed $value): mixed { return $value; }')
            ->and($php)->toContain('function makeFormatter(): \Closure { return fn (int $n): string => (string) $n; }')
            ->and($php)->toContain('public function get(): mixed { return $this->item; }')
            ->and($php)->toContain('public function &labels(): array { return $this->labels; }')
            ->and($php)->toContain('@phpstan-self-out Box<T>')
            ->and($php)->toContain('public function noSpace(): int { return 42; }')
            ->and($php)->toContain("public function withComment(): int { return // compute result\n        10 + 20 // trailing comment\n    ; }")
            ->and($php)->toContain('public function twice(int $n): int { return $n * 2; }')
            ->and($php)->toContain('public function hex(): string { return match ($this) {')
        ;
    });

    test('2. lowers anonymous short function closures (with explicit use, generics, hoisted @var Closure, inline args, and trailing comments)', function () {
        $tphp = <<<'TPHP'
<?php

function runClosures(int $factor, array $items): array
{
    $scale = function (int $x) use ($factor): int => $x * $factor;
    $id = function <T>(T $v): T => $v;
    $withComment = function (int $x): int =>
        $x + 1 // keep comment outside
    ;
    $withMatch = function (int $x): string => match ($x) {
        1 => 'one',
        default => 'many',
    };
    $mapped = array_map(function (int $n): int => $n + 1, $items);
    $ref = 0;
    $bump = function (int $delta) use (&$ref): int => $ref += $delta;

    return [$scale(3), $id('ok'), $withComment(4), $withMatch(1), $mapped, $bump(5), $ref];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/AnonShortFn.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('$scale = function (int $x) use ($factor): int { return $x * $factor; };')
            ->and($php)->toContain('$id = /** @template T @param T $v @return T */ function (mixed $v): mixed { return $v; };')
            ->and($php)->toContain("\$x + 1; } // keep comment outside\n    ;")
            ->and($php)->toContain('array_map(function (int $n): int { return $n + 1; }, $items);')
            ->and($php)->toContain('$bump = function (int $delta) use (&$ref): int { return $ref += $delta; };')
        ;

        $lsp = Lang::transpileWithMap($tphp, 'src/AnonShortFn.tphp', tolerant: true, lspMode: true);
        expect($lsp->diagnostics)->toBe([])
            ->and($lsp->code)->toContain('@var \Closure<T>(T): T $id')
            ->and(StreamWrapper::getParser()->parse($lsp->code))->not()->toBeNull()
        ;

        // Execute transpiled code to verify runtime semantics
        $fnCode = substr($php, \strlen('<?php'));
        eval($fnCode);
        $result = runClosures(4, [1, 2]);
        expect($result)->toBe([12, 'ok', 5, 'one', [2, 3], 5, 5]);
    });

    test('3. preserves no-auto-capture semantics and does not leak inner short function vars into enclosing fn (...) { ... } captures', function () {
        $tphp = <<<'TPHP'
<?php

function outerCaptureCheck(int $outer, int $explicit): \Closure
{
    return fn (int $arg): int {
        $shortClosure = function (int $p) use ($explicit): int => $p + $explicit + $leaked;
        $anon = new class() {
            public function compute(int $z): int => $z + $classLeak;
        };

        return $outer + $arg + $shortClosure(1) + $anon->compute(2);
    };
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/ShortFnCapture.tphp');

        expect(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('return function (int $arg) use ($explicit, $outer): int {')
            ->and($php)->not()->toContain('$leaked,')
            ->and($php)->not()->toContain(', $leaked)')
            ->and($php)->not()->toContain('$classLeak,')
            ->and($php)->not()->toContain(', $classLeak)')
        ;
    });

    test('4. rejects void/never return types, abstract/interface methods, __construct/__destruct, empty expressions, and missing semicolons', function () {
        $cases = [
            ["<?php\nfunction f(): void => bar();\n", 'invalid_short_function'],
            ["<?php\nfunction f(): never => throw new \\RuntimeException('x');\n", 'invalid_short_function'],
            ["<?php\nfunction f(): never-return => throw new \\RuntimeException('x');\n", 'invalid_short_function'],
            ["<?php\nfunction f(): never-returns => throw new \\RuntimeException('x');\n", 'invalid_short_function'],
            ["<?php\nfunction f(): no-return => throw new \\RuntimeException('x');\n", 'invalid_short_function'],
            ["<?php\n\$f = function (): void => bar();\n", 'invalid_short_function'],
            ["<?php\n\$f = function (): never => throw new \\RuntimeException('x');\n", 'invalid_short_function'],
            ["<?php\nabstract class A {\n    abstract public function foo(): int => 1;\n}\n", 'invalid_short_function'],
            ["<?php\ninterface I {\n    public function foo(): int => 1;\n}\n", 'invalid_short_function'],
            ["<?php\nclass C {\n    public function __construct() => 1;\n}\n", 'invalid_short_function'],
            ["<?php\nclass C {\n    public function __destruct() => 1;\n}\n", 'invalid_short_function'],
            ["<?php\nfunction emptyBody(): int => ;\n", 'missing_short_function_expression'],
            ["<?php\n\$f = function (): int => ;\n", 'missing_short_function_expression'],
            ["<?php\nfunction noSemi(): int => 1 + 2\n", 'missing_semicolon'],
        ];

        foreach ($cases as [$code, $expectedCode]) {
            try {
                Transpiler::transpile($code, 'src/BadShortFn.tphp');
                expect(false)->toBeTrue("Expected {$expectedCode} for:\n{$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe($expectedCode, "Wrong error code for:\n{$code}\nMessage: {$e->getMessage()}")
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                ;
            }
        }
    });

    test('5. handles single-character T_ENCAPSED_AND_WHITESPACE delimiters inside interpolated strings, backticks, and anonymous short functions', function () {
        $tphp = <<<'TPHP'
<?php

function makeExporter(non-empty-string $format): object
{
    return new class($format) {
        public function __construct(
            private readonly non-empty-string $format,
        ) {}

        public function getFormat(): non-empty-string => $this->format;

        public function export(list<object> $posts): non-empty-string => "{$this->format}:" . count($posts);

        public function withSemi(string $a): string => "{$a};";

        public function withBraces(string $a): string => "{$a}}{$a}{";

        public function withDelims(string $a): string => "{$a},{$a}){$a}]{$a}?";

        public function withGenericCall(string $x): string => "{$x}:" . emptyBox<int>();

        public function withBacktick(string $a): string => `{$a};`;

        public function anonShort(string $a): \Closure => function () use ($a): string => "{$a}:";

        public function anonShortSemi(string $a): \Closure => function () use ($a): string => "{$a};";
    };
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/PostExporterShortFn.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('public function export(array $posts): string { return "{$this->format}:" . count($posts); }')
            ->and($php)->toContain('public function withSemi(string $a): string { return "{$a};"; }')
            ->and($php)->toContain('public function withBraces(string $a): string { return "{$a}}{$a}{"; }')
            ->and($php)->toContain('public function withDelims(string $a): string { return "{$a},{$a}){$a}]{$a}?"; }')
            ->and($php)->toContain('public function withGenericCall(string $x): string { return "{$x}:" . /** @template-bind <int> */ emptyBox(); }')
            ->and($php)->toContain('public function withBacktick(string $a): string { return `{$a};`; }')
            ->and($php)->toContain('public function anonShort(string $a): \Closure { return function () use ($a): string { return "{$a}:"; }; }')
            ->and($php)->toContain('public function anonShortSemi(string $a): \Closure { return function () use ($a): string { return "{$a};"; }; }')
        ;

        $lsp = Lang::transpileWithMap($tphp, 'src/PostExporterShortFn.tphp', tolerant: true, lspMode: true);
        expect($lsp->diagnostics)->toBe([])
            ->and(StreamWrapper::getParser()->parse($lsp->code))->not()->toBeNull()
        ;
    });
});
