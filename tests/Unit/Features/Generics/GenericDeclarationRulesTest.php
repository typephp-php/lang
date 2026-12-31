<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Lsp\DiagnosticFilter;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;

describe('Transpiler: Forbidden Generic Declarations (Properties, Constants, Anonymous Classes & Placement)', function () {
    test('1. rejects generic template declarations on properties, multi-properties, and promoted parameters', function () {
        $cases = [
            "<?php\nclass C {\n    public <T> \$foo;\n}\n",
            "<?php\nclass C {\n    public <T> int \$foo;\n}\n",
            "<?php\nclass C {\n    public readonly <T of object> T \$foo;\n}\n",
            "<?php\nclass C {\n    protected <> \$foo;\n}\n",
            "<?php\nclass C {\n    public \$foo<T>;\n}\n",
            "<?php\nclass C {\n    public int \$foo<T>;\n}\n",
            "<?php\nclass C {\n    public int \$foo<T> = 1;\n}\n",
            "<?php\nclass C {\n    public \$foo<>;\n}\n",
            "<?php\nclass C {\n    public int \$a = 1, \$b<T> = 2;\n}\n",
            "<?php\nclass C {\n    public \$a = 1, \$b<T> = 2;\n}\n",
            "<?php\nclass C {\n    public function __construct(public <T> int \$foo) {}\n}\n",
            "<?php\nclass C {\n    public function __construct(public int \$foo<T>) {}\n}\n",
            "<?php\nclass C(public <T> int \$foo) {}\n",
            "<?php\nclass C(public int \$foo<T>) {}\n",
            "<?php\nclass C(public int \$a = 1, public int \$b<T> = 2) {}\n",
            "<?php\nclass C(public int \$foo<>) {}\n",
        ];

        foreach ($cases as $code) {
            try {
                Transpiler::transpile($code, 'src/BadGenericProp.tphp');
                expect(false)->toBeTrue("Expected invalid_generic_property for:\n{$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe('invalid_generic_property', "Wrong code for:\n{$code}\nMessage: {$e->getMessage()}")
                    ->and($e->getMessage())->toContain('Properties cannot declare generic type parameters')
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                    ->and($e->endOffset)->toBeGreaterThan($e->startOffset)
                ;
            }
        }
    });

    test('2. rejects generic template declarations on class and global constants', function () {
        $cases = [
            "<?php\nclass C {\n    public const <T> FOO = 1;\n}\n",
            "<?php\nclass C {\n    public const <T> int FOO = 1;\n}\n",
            "<?php\nclass C {\n    public <T> const FOO = 1;\n}\n",
            "<?php\nclass C {\n    public const FOO<T> = 1;\n}\n",
            "<?php\nclass C {\n    public const int FOO<T> = 1;\n}\n",
            "<?php\nclass C {\n    public const FOO<> = 1;\n}\n",
            "<?php\nclass C {\n    public const A = 1, B<T> = 2;\n}\n",
            "<?php\nconst <T> FOO = 1;\n",
            "<?php\nconst FOO<T> = 1;\n",
            "<?php\nconst int FOO<T> = 1;\n",
        ];

        foreach ($cases as $code) {
            try {
                Transpiler::transpile($code, 'src/BadGenericConst.tphp');
                expect(false)->toBeTrue("Expected invalid_generic_constant for:\n{$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe('invalid_generic_constant', "Wrong code for:\n{$code}\nMessage: {$e->getMessage()}")
                    ->and($e->getMessage())->toContain('Constants cannot declare generic type parameters')
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                    ->and($e->endOffset)->toBeGreaterThan($e->startOffset)
                ;
            }
        }
    });

    test('3. rejects generic template declarations on anonymous classes', function () {
        $cases = [
            "<?php\n\$o = new class<T> {};\n",
            "<?php\n\$o = new class<T>(1) {};\n",
            "<?php\n\$o = new readonly class<T> {};\n",
            "<?php\n\$o = new #[MyAttr] class<T> extends Base<int> {};\n",
            "<?php\n\$o = new class<> {};\n",
            "<?php\n\$o = new class(1)<T> {};\n",
        ];

        foreach ($cases as $code) {
            try {
                Transpiler::transpile($code, 'src/BadGenericAnon.tphp');
                expect(false)->toBeTrue("Expected invalid_generic_anonymous_class for:\n{$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe('invalid_generic_anonymous_class', "Wrong code for:\n{$code}\nMessage: {$e->getMessage()}")
                    ->and($e->getMessage())->toContain('Anonymous classes cannot declare generic type parameters')
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                    ->and($e->endOffset)->toBeGreaterThan($e->startOffset)
                ;
            }
        }
    });

    test('4. rejects Java-style template placement before function or class keywords with helpful guidance', function () {
        $cases = [
            ["<?php\nclass C {\n    public <T> function foo(T \$x): T { return \$x; }\n}\n", 'after the method name'],
            ["<?php\nclass C {\n    public static <T, U> function bar(T \$a, U \$b): void {}\n}\n", 'after the method name'],
            ["<?php\nfinal <T> class Box {}\n", 'after the class name'],
        ];

        foreach ($cases as [$code, $expectedHint]) {
            try {
                Transpiler::transpile($code, 'src/BadPlacement.tphp');
                expect(false)->toBeTrue("Expected invalid_template_placement for:\n{$code}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe('invalid_template_placement', "Wrong code for:\n{$code}\nMessage: {$e->getMessage()}")
                    ->and($e->getMessage())->toContain($expectedHint)
                    ->and($e->startOffset)->toBeGreaterThanOrEqual(0)
                    ->and($e->endOffset)->toBeGreaterThan($e->startOffset)
                ;
            }
        }
    });

    test('5. keeps valid generic type usages, comparisons, hooks, constructor templates, and shorthand arrows completely unaffected', function () {
        $valid = <<<'TPHP'
<?php

const FOO = 1 < 2;

class Box<T>
{
    public const int A = 1;
    public const bool B = 1 < 2;

    public Box<int> $nested;
    public list<T> $items = [];
    public Closure<R>(R): R $cb;
    public bool $flag = FOO < 10;
    public int $hooked {
        get => 1 < 2 ? 1 : 0;
    }

    public function __construct<U>(public T $value, public ?U $extra = null) {}

    public function make(): object
    {
        $arrow = static <V>(V $x): V => $x;

        return new class extends Box<int> implements Countable {
            public function count(): int
            {
                return 0;
            }
        };
    }
}
TPHP;

        $php = Transpiler::transpile($valid, 'src/ValidGenerics.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($valid, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('/** @var Box<int> */ public Box $nested;')
            ->and($php)->toContain('/** @var list<T> */ public array $items = [];')
            ->and($php)->toContain('/** @var Closure<R>(R): R */ public \Closure $cb;')
            ->and($php)->toContain('public bool $flag = FOO < 10;')
            ->and($php)->toContain('new /** @extends Box<int> */ class extends Box implements Countable')
        ;
    });

    test('6. emits pinpoint UTF-16 LSP ranges and recovers surrounding valid declarations in tolerant mode', function () {
        $cases = [
            [
                "<?php\n\nclass C {\n    public <T> int \$foo;\n}\n",
                'invalid_generic_property',
                ['start' => ['line' => 3, 'character' => 11], 'end' => ['line' => 3, 'character' => 14]],
            ],
            [
                "<?php\n\nclass C {\n    public int \$foo<T>;\n}\n",
                'invalid_generic_property',
                ['start' => ['line' => 3, 'character' => 19], 'end' => ['line' => 3, 'character' => 22]],
            ],
            [
                "<?php\n\nclass C {\n    public const FOO<T> = 1;\n}\n",
                'invalid_generic_constant',
                ['start' => ['line' => 3, 'character' => 20], 'end' => ['line' => 3, 'character' => 23]],
            ],
            [
                "<?php\n\n\$o = new class<T> {};\n",
                'invalid_generic_anonymous_class',
                ['start' => ['line' => 2, 'character' => 14], 'end' => ['line' => 2, 'character' => 17]],
            ],
            [
                "<?php\n\nclass C {\n    public <T> function foo(T \$x): T { return \$x; }\n}\n",
                'invalid_template_placement',
                ['start' => ['line' => 3, 'character' => 11], 'end' => ['line' => 3, 'character' => 14]],
            ],
        ];

        foreach ($cases as [$source, $expectedCode, $expectedRange]) {
            $res = Lang::transpileWithMap($source, 'src/RuleLsp.tphp', tolerant: true, lspMode: true);
            $diags = DiagnosticFilter::fromTranspileErrors($res->diagnostics, $source);

            expect($diags)->toHaveCount(1)
                ->and($diags[0]['severity'])->toBe(1)
                ->and($diags[0]['source'])->toBe('tphp')
                ->and($diags[0]['code'])->toBe($expectedCode)
                ->and($diags[0]['range'])->toBe($expectedRange)
            ;
        }

        $withRecovery = <<<'TPHP'
<?php

class C
{
    public int $bad<T>;

    public positive-int $good = 1;
}

function after<U>(U $x): U
{
    return $x;
}
TPHP;

        $res = Lang::transpileWithMap($withRecovery, 'src/Recovery.tphp', tolerant: true);
        expect($res->hasErrors())->toBeTrue()
            ->and($res->diagnostics)->toHaveCount(1)
            ->and($res->diagnostics[0]->errorCode)->toBe('invalid_generic_property')
            ->and(substr_count($res->code, "\n"))->toBe(substr_count($withRecovery, "\n"))
            ->and($res->code)->toContain('/** @var positive-int */ public int $good = 1;')
            ->and($res->code)->toContain('/** @template U @param U $x @return U */ function after(mixed $x): mixed')
        ;
    });
});
