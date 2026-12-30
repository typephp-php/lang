<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;

describe('GenericArityChecker: Tier 1 Built-In Generic Arity & Range Warnings (LSP-only)', function () {
    afterEach(function () {
        Lang::reset();
        GenericArityChecker::reset();
    });

    test('1. warns on wrong argument counts for single-arg, two-arg, and 1-or-2-arg built-in generic types', function () {
        $cases = [
            ['list<int, string>', 'array<K, V>'],
            ['non-empty-list<int, string>', 'non-empty-array<K, V>'],
            ['non-empty-array-list<int, string>', 'non-empty-array<K, V>'],
            ['array<int, string, bool>', 'at most 2'],
            ['non-empty-array<int, string, bool>', 'at most 2'],
            ['iterable<int, string, bool>', 'at most 2'],
            ['class-string<Animal, Dog>', 'exactly 1'],
            ['interface-string<Countable, Stringable>', 'exactly 1'],
            ['trait-string<TraitA, TraitB>', 'exactly 1'],
            ['enum-string<EnumA, EnumB>', 'exactly 1'],
            ['key-of<A, B>', 'exactly 1'],
            ['value-of<A, B>', 'exactly 1'],
            ['new<Foo, Bar>', 'exactly 1'],
            ['int-mask-of<1, 2>', 'int-mask'],
            ['class-string-map<T>', 'exactly 2'],
            ['class-string-map<T, V, X>', 'exactly 2'],
            ['int<0>', 'int<0, max>'],
            ['int<0, 10, 20>', 'exactly 2'],
            ['float<0.0>', 'float<0.0, max>'],
            ['float<0.0, 1.0, 2.0>', 'exactly 2'],
        ];

        foreach ($cases as [$typeExpr, $expectedHint]) {
            $tphp = "<?php\n\nfunction f({$typeExpr} \$x): void {}\n";
            $warnings = GenericArityChecker::check($tphp, 'src/BuiltinArity.tphp');

            expect($warnings)->toHaveCount(1, "Expected 1 warning for {$typeExpr}")
                ->and($warnings[0]['severity'])->toBe(2)
                ->and($warnings[0]['source'])->toBe('tphp')
                ->and($warnings[0]['code'])->toBe('invalid_type_argument_count')
                ->and($warnings[0]['message'])->toContain($expectedHint)
                ->and($warnings[0]['range']['start']['line'])->toBe(2)
            ;
        }
    });

    test('2. warns on inverted literal bounds for int<min, max> and float<min, max>', function () {
        $cases = [
            'int<10, 1>',
            'int<5, -2>',
            'int<-1, -10>',
            'int<max, min>',
            'float<5.5, 1.2>',
            'float<0.5, -0.5>',
            'float<max, min>',
        ];

        foreach ($cases as $typeExpr) {
            $tphp = "<?php\n\nfunction f({$typeExpr} \$x): void {}\n";
            $warnings = GenericArityChecker::check($tphp, 'src/BuiltinRange.tphp');

            expect($warnings)->toHaveCount(1, "Expected 1 warning for {$typeExpr}")
                ->and($warnings[0]['severity'])->toBe(2)
                ->and($warnings[0]['source'])->toBe('tphp')
                ->and($warnings[0]['code'])->toBe('invalid_type_range')
                ->and($warnings[0]['message'])->toContain('cannot exceed')
                ->and($warnings[0]['range']['start']['line'])->toBe(2)
            ;
        }
    });

    test('3. warns on type arguments passed to non-generic built-in types and Closure/callable without a signature', function () {
        $cases = [
            'string<int>',
            'bool<true>',
            'boolean<false>',
            'true<int>',
            'false<int>',
            'null<int>',
            'void<int>',
            'never<int>',
            'mixed<int>',
            'object<Foo>',
            'resource<int>',
            'open-resource<int>',
            'closed-resource<int>',
            'scalar<int>',
            'number<int>',
            'numeric<int>',
            'array-key<int>',
            'integer<0, 10>',
            'double<0.0, 1.0>',
            'positive-int<1, 5>',
            'negative-int<-5, -1>',
            'non-negative-int<0, 5>',
            'non-positive-int<-5, 0>',
            'non-zero-int<1, 5>',
            'unsigned-int<0, 5>',
            'non-empty-string<int>',
            'numeric-string<int>',
            'lowercase-string<int>',
            'uppercase-string<int>',
            'non-empty-lowercase-string<int>',
            'non-empty-uppercase-string<int>',
            'literal-string<int>',
            'truthy-string<int>',
            'non-falsy-string<int>',
            'callable-string<int>',
            'positive-float<1.0, 2.0>',
            'negative-float<-2.0, -1.0>',
            'non-negative-float<0.0, 2.0>',
            'non-positive-float<-2.0, 0.0>',
            'non-zero-float<1.0, 2.0>',
            'finite-float<0.0, 1.0>',
            'truthy<int>',
            'falsy<int>',
            'falsey<int>',
            'Closure<int>',
            '\\Closure<string>',
            'callable<int>',
            'pure-callable<int>',
            'static-closure<int>',
            'static-pure-closure<int>',
        ];

        foreach ($cases as $typeExpr) {
            $tphp = "<?php\n\nfunction f({$typeExpr} \$x): void {}\n";
            $warnings = GenericArityChecker::check($tphp, 'src/BuiltinNonGeneric.tphp');

            expect($warnings)->toHaveCount(1, "Expected 1 warning for {$typeExpr}")
                ->and($warnings[0]['severity'])->toBe(2)
                ->and($warnings[0]['source'])->toBe('tphp')
                ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
                ->and($warnings[0]['message'])->toContain('does not accept type arguments')
                ->and($warnings[0]['range']['start']['line'])->toBe(2)
            ;
        }
    });

    test('4. stays permissive in Transpiler (consistent with userland arity) and reports pinpoint UTF-16 ranges inside nested generics, typed locals, and call sites', function () {
        $tphp = <<<'TPHP'
<?php

function hello(string<int> $message): void {}

function nested(Box<list<int, string>> $b): void
{
    int<10, 1> $badLocal = 5;
    $x = new Box<Closure<int>>();
    $y = emptyBox<int<0>>();
}
TPHP;

        // Transpiler stays purely syntactic (no compile-time TranspileError)
        $php = Transpiler::transpile($tphp, 'src/LspOnly.tphp');
        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        $staticClosurePhp = Transpiler::transpile("<?php\n\nfunction f(static-closure<int> \$a, static-pure-closure<int> \$b): void {}\n", 'src/StaticClosure.tphp');
        expect($staticClosurePhp)->toContain('\Closure $a')
            ->and($staticClosurePhp)->toContain('\Closure $b')
            ->and(StreamWrapper::getParser()->parse($staticClosurePhp))->not()->toBeNull()
        ;

        $warnings = GenericArityChecker::check($tphp, 'src/LspOnly.tphp');

        expect($warnings)->toHaveCount(5)
            ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[0]['range'])->toBe([
                'start' => ['line' => 2, 'character' => 21],
                'end' => ['line' => 2, 'character' => 26],
            ])
            ->and($warnings[1]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[1]['range'])->toBe([
                'start' => ['line' => 4, 'character' => 24],
                'end' => ['line' => 4, 'character' => 37],
            ])
            ->and($warnings[2]['code'])->toBe('invalid_type_range')
            ->and($warnings[2]['range'])->toBe([
                'start' => ['line' => 6, 'character' => 7],
                'end' => ['line' => 6, 'character' => 14],
            ])
            ->and($warnings[3]['code'])->toBe('non_generic_type_arguments')
            ->and($warnings[3]['range'])->toBe([
                'start' => ['line' => 7, 'character' => 24],
                'end' => ['line' => 7, 'character' => 29],
            ])
            ->and($warnings[4]['code'])->toBe('invalid_type_argument_count')
            ->and($warnings[4]['range'])->toBe([
                'start' => ['line' => 8, 'character' => 21],
                'end' => ['line' => 8, 'character' => 24],
            ])
        ;
    });

    test('5. produces zero false positives on valid built-in generics, equal bounds, constant bounds, int-mask, generic callables, and self/static/parent', function () {
        $valid = <<<'TPHP'
<?php

class Box<T>
{
    public list<int> $a = [];
    public non-empty-list<string> $b;
    public array<string> $c = [];
    public array<string, int> $d = [];
    public non-empty-array<int> $e;
    public non-empty-array<array-key, mixed> $f;
    public iterable<int> $g = [];
    public iterable<string, int> $h = [];
    public class-string<Box<int>> $i;
    public interface-string<Countable> $j;
    public trait-string<SomeTrait> $k;
    public enum-string<SomeEnum> $l;
    public class-string-map<T of object, T> $m;
    public key-of<Status::*> $n;
    public value-of<Status::*> $o;
    public int-mask<1> $p = 1;
    public int-mask<1, 2, 4> $q = 3;
    public int-mask-of<MY_FLAG_*> $r;
    public int<0, max> $s = 0;
    public int<min, 10> $t = 0;
    public int<-10, -1> $u = -5;
    public int<5, 5> $v = 5;
    public int<MIN_VAL, MAX_VAL> $constBounds = 0;
    public float<-0.5, 1.5> $w = 0.0;
    public float<1.0, 1.0> $x = 1.0;
    public float<min, max> $y = 0.0;
    public new<stdClass> $z;
    public Closure<R>(R): R $cb;
    public callable<R>(R): list<R> $fn;
    public self<int> $selfRef;
    public static<int> $staticRef;
    public parent<int> $parentRef;
    public Box<int> $userGeneric;
}
TPHP;

        expect(GenericArityChecker::check($valid, 'src/ValidTier1Lsp.tphp'))->toBe([]);
    });
});
