<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Lsp\HoverEnricher;
use TypePHP\Lang\Internal\Lsp\UnusedTemplateChecker;
use TypePHP\Lang\Lang;

describe('LSP Parity: Short Functions (function ... => expr;)', function () {
    afterEach(function () {
        Lang::reset();
        GenericArityChecker::reset();
        HoverEnricher::reset();
    });

    test('1. GenericArityChecker and UnusedTemplateChecker inspect short function and closure bodies', function () {
        $tphp = <<<'TPHP'
<?php

class Plain {}

class Service
{
    public function used<T>(T $val): Box<T> => new Box<T>($val);

    public function unused<T>(): int => 42;

    public function badArity(): object => new Plain<int>();

    public function badClosure(): \Closure => function (): object => new Plain<string>();
}
TPHP;

        $arityWarnings = GenericArityChecker::check($tphp, 'src/ShortFnArity.tphp');
        expect($arityWarnings)->toHaveCount(2)
            ->and($arityWarnings[0]['code'])->toBe('non_generic_type_arguments')
            ->and($arityWarnings[0]['range']['start']['line'])->toBe(10)
            ->and($arityWarnings[1]['code'])->toBe('non_generic_type_arguments')
            ->and($arityWarnings[1]['range']['start']['line'])->toBe(12)
        ;

        $unusedWarnings = UnusedTemplateChecker::check($tphp);
        expect($unusedWarnings)->toHaveCount(1)
            ->and($unusedWarnings[0]['code'])->toBe('unused_template_parameter')
            ->and($unusedWarnings[0]['message'])->toContain("'T'")
            ->and($unusedWarnings[0]['range']['start']['line'])->toBe(8)
        ;
    });

    test('2. HoverEnricher preserves rich signatures and docblocks on short methods and arrow-callable return types', function () {
        $tphp = <<<'TPHP'
<?php

namespace ShortHover;

class Math
{
    /**
     * Adds two positive integers.
     */
    public function add(positive-int $a, positive-int $b): positive-int => $a + $b;

    public function make(): (positive-int) => non-empty-string => fn (int $n): string => (string) $n;

    public function next(): int => 1;
}
TPHP;

        $addHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace ShortHover;\nclass Math {\n    public function add(int \$a, int \$b): int;\n}\n```",
        ], $tphp, 'src/Math.tphp');

        expect($addHover['value'])->toContain('public function add(positive-int $a, positive-int $b): positive-int;')
            ->and($addHover['value'])->toContain('Adds two positive integers.')
        ;

        $makeHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace ShortHover;\nclass Math {\n    public function make(): \\Closure;\n}\n```",
        ], $tphp, 'src/Math.tphp');

        expect($makeHover['value'])->toContain('public function make(): (positive-int) => non-empty-string;')
            ->and($makeHover['value'])->not()->toContain('fn (int $n)')
        ;

        $nextHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace ShortHover;\nclass Math {\n    public function next(): int;\n}\n```",
        ], $tphp, 'src/Math.tphp');

        expect($nextHover['value'])->toContain('public function next(): int;')
            ->and($nextHover['value'])->not()->toContain('Adds two positive integers.')
        ;
    });

    test('3. CompletionEnricher does not suggest auto-captured outer variables inside anonymous short function closures', function () {
        $src = <<<'TPHP'
<?php

function demo(int $outer): \Closure
{
    return function (int $arg): int => $
}
TPHP;

        $items = CompletionEnricher::shortClosureOuterVariableCompletions(
            $src,
            CompletionEnricher::utf16PositionToByteOffset($src, 4, 40),
            4,
            40,
        );

        expect($items)->toBe([]);
    });

    test('4. SourceMap maps lines 1:1 inside multi-line short function expressions', function () {
        $src = <<<'TPHP'
<?php

function mapExpr(int $x): int =>
    $x + 1;
TPHP;

        $res = Lang::transpileWithMap($src, 'src/ShortMap.tphp', tolerant: true, lspMode: true);
        $genPos = $res->sourceMap->toGeneratedPosition(3, 4, utf16: true);
        $srcPos = $res->sourceMap->toSourcePosition($genPos['line'], $genPos['column'], utf16: true);

        expect($res->diagnostics)->toBe([])
            ->and($genPos['line'])->toBe(3)
            ->and($srcPos['line'])->toBe(3)
            ->and($srcPos['column'])->toBe(4)
        ;
    });

    test('5. GenericArityChecker and HoverEnricher handle short methods containing single-character interpolated string delimiters', function () {
        $tphp = <<<'TPHP'
<?php

namespace InterpShort;

class Plain {}

class Exporter
{
    /**
     * Exports items.
     */
    public function export(string $format, list<string> $posts): non-empty-string => "{$format}:" . count($posts) . (string) new Plain<int>();

    public function after(): int => 1;
}
TPHP;

        $warnings = GenericArityChecker::check($tphp, 'src/InterpShort.tphp');
        expect($warnings)->toHaveCount(1)
            ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[0]['range']['start']['line'])->toBe(11)
        ;

        $afterHover = HoverEnricher::enrich([
            'kind' => 'markdown',
            'value' => "```php\n<?php\nnamespace InterpShort;\nclass Exporter {\n    public function after(): int;\n}\n```",
        ], $tphp, 'src/InterpShort.tphp');

        expect($afterHover['value'])->toContain('public function after(): int;')
            ->and($afterHover['value'])->not()->toContain('Exports items.')
        ;
    });
});
