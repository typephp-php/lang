<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\UnusedTemplateChecker;

describe('UnusedTemplateChecker (LSP Warnings)', function () {
    test('warns on unused generic template parameters on functions, methods, closures, arrows, non-empty classes, and generic type aliases', function () {
        $tphp = <<<'TPHP'
<?php

function foo<T>($bar)
{
}

function pair<T, U>(T $a): T
{
    return $a;
}

function selfBoundOnly<T of Comparable<T>>($bar): void {}

function ignoreNonTypes<T>($T)
{
    $s = 'T'; // T

    return $T;
}

interface Repo
{
    public function find<T>($id);
}

class UnusedClass<T>
{
    public int $count = 0;

    public function wrap<T>(T $x): T
    {
        return $x;
    }

    type BadPair<A, B> = array{0: A};
}

$closure = function<T>($x) {
    return $x;
};
$arrow = <T>($x) => $x;
TPHP;

        $warnings = UnusedTemplateChecker::check($tphp);

        expect($warnings)->toHaveCount(9);

        foreach ($warnings as $diag) {
            expect($diag['severity'])->toBe(2)
                ->and($diag['source'])->toBe('tphp')
                ->and($diag['code'])->toBe('unused_template_parameter')
            ;
        }

        expect($warnings[0]['message'])->toContain("'T'")
            ->and($warnings[0]['range']['start'])->toBe(['line' => 2, 'character' => 13])
            ->and($warnings[0]['range']['end'])->toBe(['line' => 2, 'character' => 14])
            ->and($warnings[1]['message'])->toContain("'U'")
            ->and($warnings[1]['range']['start']['line'])->toBe(6)
            ->and($warnings[2]['message'])->toContain("'T'")
            ->and($warnings[2]['range']['start']['line'])->toBe(11)
            ->and($warnings[3]['message'])->toContain("'T'")
            ->and($warnings[3]['range']['start']['line'])->toBe(13)
            ->and($warnings[4]['message'])->toContain("'T'")
            ->and($warnings[4]['range']['start']['line'])->toBe(22)
            ->and($warnings[5]['message'])->toContain("'T'")
            ->and($warnings[5]['range']['start']['line'])->toBe(25)
            ->and($warnings[6]['message'])->toContain("'B'")
            ->and($warnings[6]['range']['start']['line'])->toBe(34)
            ->and($warnings[7]['message'])->toContain("'T'")
            ->and($warnings[7]['range']['start']['line'])->toBe(37)
            ->and($warnings[8]['message'])->toContain("'T'")
            ->and($warnings[8]['range']['start']['line'])->toBe(40)
        ;
    });

    test('produces zero false positives when templates are used in signatures, bodies, PHPDocs, cross-bounds, typestates, or empty phantom classes', function () {
        $tphp = <<<'TPHP'
<?php

function usedInParam<T>(T $x): void {}
function usedInReturn<T>(): Box<T> { return new Box<T>(); }
function usedInBodyNew<T>(): object { return new Box<T>(); }
function usedInBodyLocal<T>(mixed $x): void { T $v = $x; }
function usedInBodyCall<T>(): void { emptyBox<T>(); }
function usedInCrossBound<T, U of Box<T>>(U $box): U { return $box; }
function usedInCrossDefault<T, U = T>(U $x): U { return $x; }
function usedInNestedArrow<T>(): Closure { return fn (T $x): T => $x; }

/**
 * @param T $bar
 */
function usedInDocblock<T>($bar): void {}

function usedInInlineDoc<T>(mixed $x): void
{
    /** @var T $x */
    echo $x;
}

class Session<TState of 'guest'|'auth' = 'guest'>
{
    public function login(): $this mutates <'auth'>
    {
        return $this;
    }
}

class PhantomMarker<T> {}

class SubBox<T> extends BaseBox<T>
{
    public int $version = 1;
}

/**
 * @property T $value
 */
class DocPropHolder<T>
{
    public mixed $raw = null;
}

class AliasUser<T>
{
    type Items = list<T>;

    public Items $items = [];
}

class GoodPairHolder
{
    type GoodPair<A, B = A> = array{0: A, 1: B};
}
TPHP;

        expect(UnusedTemplateChecker::check($tphp))->toBe([]);
    });

    test('recognizes template usages inside attributed anonymous classes and untyped PHP 8.4 property hooks', function () {
        $tphp = <<<'TPHP'
<?php

class Box<T> {}

class WithAnon<T>
{
    public function make(): object
    {
        return new #[MyAttr] class extends Box<T> {};
    }
}

class WithUntypedHook<T>
{
    public $value {
        set(T $v) {
            $this->value = $v;
        }
    }
}
TPHP;

        expect(UnusedTemplateChecker::check($tphp))->toBe([]);
    });
});
