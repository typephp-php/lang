<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;

describe('TDD: Core Parser Hardening (DNF Arrow Returns, Semi-Reserved Keywords, Compact Boundaries & >= / >>= Generics)', function () {
    afterEach(function () {
        Lang::reset();
        GenericArityChecker::reset();
    });

    test('1. preserves DNF and parenthesized return types on arrow and short functions without misparsing body => as an arrow callable type', function () {
        $tphp = <<<'TPHP'
<?php

$a = fn (): null|(Foo&Bar) => null;
$b = fn (object $obj): null|(Foo&Bar) => $obj;
$c = fn (): (int) => 42;
$g = fn (): null|(Box<int>&Countable) => null;

function pickDnf(object $obj): null|(Foo&Bar) => $obj;
function pickDnfNull(): null|(Foo&Bar) => null;
function parenCast(): (int) => 42;
function parenIntersection(object $obj): (Foo&Bar) => $obj;
function parenRefinement(): (positive-int) => 1;
function richDnf(): null|(Box<int>&Countable) => null;

// Genuine arrow-callable return types must continue working
function makeSingle(): (int) => string => fn (int $n): string => (string) $n;
function makeCurried(): (int) => (string) => bool => fn (int $a): \Closure => fn (string $b): bool => true;
function makeUnion(): null|((int) => string) => null;
function makeBlock(): (int) => string
{
    return fn (int $n): string => (string) $n;
}
$arrowMake = fn (): (int) => string => fn (int $n): string => (string) $n;

interface Maker
{
    public function make(): (int) => string;
}

abstract class AbstractMaker
{
    abstract public function make(): (int) => string;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/DnfArrowReturns.tphp');
        $lsp = Lang::transpileWithMap($tphp, 'src/DnfArrowReturns.tphp', tolerant: true, lspMode: true);

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($lsp->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and(StreamWrapper::getParser()->parse($lsp->code))->not()->toBeNull()
            ->and($php)->toContain('$a = fn (): null|(Foo&Bar) => null;')
            ->and($php)->toContain('$b = fn (object $obj): null|(Foo&Bar) => $obj;')
            ->and($php)->toContain('$c = /** @return (int) */ fn (): int => 42;')
            ->and($php)->toContain('$g = /** @return null|(Box<int>&Countable) */ fn (): null|(Box&Countable) => null;')
            ->and($php)->toContain('function pickDnf(object $obj): null|(Foo&Bar) { return $obj; }')
            ->and($php)->toContain('function pickDnfNull(): null|(Foo&Bar) { return null; }')
            ->and($php)->toContain('/** @return (int) */ function parenCast(): int { return 42; }')
            ->and($php)->toContain('/** @return (Foo&Bar) */ function parenIntersection(object $obj): Foo&Bar { return $obj; }')
            ->and($php)->toContain('/** @return (positive-int) */ function parenRefinement(): int { return 1; }')
            ->and($php)->toContain('/** @return null|(Box<int>&Countable) */ function richDnf(): null|(Box&Countable) { return null; }')
            ->and($php)->toContain('/** @return \Closure(int): string */ function makeSingle(): \Closure { return fn (int $n): string => (string) $n; }')
            ->and($php)->toContain('/** @return \Closure(int): (\Closure(string): bool) */ function makeCurried(): \Closure { return fn (int $a): \Closure => fn (string $b): bool => true; }')
            ->and($php)->toContain('/** @return null|(\Closure(int): string) */ function makeUnion(): null|\Closure { return null; }')
            ->and($php)->toContain('/** @return \Closure(int): string */ function makeBlock(): \Closure')
            ->and($php)->toContain('$arrowMake = /** @return \Closure(int): string */ fn (): \Closure => fn (int $n): string => (string) $n;')
            ->and($php)->toContain('/** @return \Closure(int): string */ public function make(): \Closure;')
            ->and($php)->toContain('/** @return \Closure(int): string */ abstract public function make(): \Closure;')
        ;
    });

    test('2. ignores semi-reserved keywords (fn, function, const, class) after -> / ?-> and as named-argument labels in Transpiler and TphpWalker', function () {
        $tphp = <<<'TPHP'
<?php

function callKeywords(object $obj, mixed $x): void
{
    $obj->fn('hello');
    $obj?->fn(123);
    $obj->function('hello');
    $obj?->function(456);
    $obj->const->map<int>($x);
    $obj?->const->map<string>($x);
    $obj->class->map<bool>($x);
    foo(fn: 'hello', function: 'world', const: 1, class: 'btn', box: new Box<int>(1));
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/SemiReservedCalls.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain("\$obj->fn('hello');")
            ->and($php)->toContain('$obj?->fn(123);')
            ->and($php)->toContain("\$obj->function('hello');")
            ->and($php)->toContain('$obj?->function(456);')
            ->and($php)->toContain('$obj->const-> /** @template-bind <int> */ map($x);')
            ->and($php)->toContain('$obj?->const-> /** @template-bind <string> */ map($x);')
            ->and($php)->toContain('$obj->class-> /** @template-bind <bool> */ map($x);')
            ->and($php)->toContain("foo(fn: 'hello', function: 'world', const: 1, class: 'btn', box: /** @var Box<int> */ new Box(1));")
            ->and($php)->not()->toContain("@return 'hello'")
        ;

        $walkerSrc = <<<'TPHP'
<?php

class Plain {}

function walkerKeywords(object $obj): void
{
    $obj->const->run(new Plain<int>());
    foo(const: 1, box: new Plain<string>());
    $obj->fn(new Plain<bool>());
    $obj?->function(new Plain<float>());
}
TPHP;

        $warnings = GenericArityChecker::check($walkerSrc, 'src/WalkerKeywords.tphp');

        expect($warnings)->toHaveCount(4)
            ->and($warnings[0]['range']['start']['line'])->toBe(6)
            ->and($warnings[1]['range']['start']['line'])->toBe(7)
            ->and($warnings[2]['range']['start']['line'])->toBe(8)
            ->and($warnings[3]['range']['start']['line'])->toBe(9)
        ;
    });

    test('3. preserves token boundaries when stripping compact generics and primary constructors adjacent to extends/implements', function () {
        $tphp = <<<'TPHP'
<?php

class A<T>extends Base {}
class B<T>implements Contract {}
class C extends Base<int>implements Contract {}
class D<T>extends Base<T>implements Contract<T> {}
class E(public positive-int $id)extends Base($id) {}
class F(public positive-int $id)implements Contract {}
class G(positive-int $id)extends Base($id){
    public bool $ready;
    init {
        $this->ready = true;
    }
}
class Spaced<T> extends Base<T> implements Contract {}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/CompactHeaders.tphp');
        $lsp = Lang::transpileWithMap($tphp, 'src/CompactHeaders.tphp', tolerant: true, lspMode: true);

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($lsp->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and(StreamWrapper::getParser()->parse($lsp->code))->not()->toBeNull()
            ->and($php)->toContain('class A extends Base {}')
            ->and($php)->toContain('class B implements Contract {}')
            ->and($php)->toContain('class C extends Base implements Contract {}')
            ->and($php)->toContain('class D extends Base implements Contract {}')
            ->and($php)->toContain('class E extends Base {')
            ->and($php)->toContain('class F implements Contract {')
            ->and($php)->toContain('class G extends Base{')
            ->and($php)->toContain('class Spaced extends Base implements Contract {}')
            ->and($php)->not()->toContain('class Spaced  extends')
        ;
    });

    test('4. splits >= (T_IS_GREATER_OR_EQUAL) and >>= (T_SR_EQUAL) in TokenStream and transpiles compact generic bounds/aliases before =', function () {
        $geSrc = '<?php type Pair<T>=int;';
        $gePos = (int) strpos($geSrc, '>=');
        $geStream = TokenStream::fromSource($geSrc, 'ge.tphp');

        while (! $geStream->eof() && ! $geStream->isClosingAngle()) {
            $geStream->advance();
        }

        $beforeGe = $geStream->checkpoint();
        expect($geStream->isClosingAngle())->toBeTrue();

        $gtTok = $geStream->consumeClosingAngle();
        expect($gtTok?->text)->toBe('>')
            ->and($gtTok?->pos)->toBe($gePos)
            ->and($geStream->current()?->text)->toBe('=')
            ->and($geStream->current()?->pos)->toBe($gePos + 1)
            ->and($geStream->isClosingAngle())->toBeFalse()
        ;

        $geStream->rollback($beforeGe);
        expect($geStream->current()?->id)->toBe(\T_IS_GREATER_OR_EQUAL)
            ->and($geStream->current()?->pos)->toBe($gePos)
        ;

        $srEqSrc = '<?php class D<T of list<Box<int>>=array> {}';
        $srEqPos = (int) strpos($srEqSrc, '>>=');
        $srEqStream = TokenStream::fromSource($srEqSrc, 'sreq.tphp');

        while (! $srEqStream->eof() && ! $srEqStream->isClosingAngle()) {
            $srEqStream->advance();
        }

        $beforeSrEq = $srEqStream->checkpoint();
        expect($srEqStream->isClosingAngle())->toBeTrue();

        $firstGt = $srEqStream->consumeClosingAngle();
        $betweenSrEq = $srEqStream->checkpoint();
        expect($firstGt?->text)->toBe('>')
            ->and($firstGt?->pos)->toBe($srEqPos)
            ->and($srEqStream->isClosingAngle())->toBeTrue()
        ;

        $secondGt = $srEqStream->consumeClosingAngle();
        expect($secondGt?->text)->toBe('>')
            ->and($secondGt?->pos)->toBe($srEqPos + 1)
            ->and($srEqStream->current()?->text)->toBe('=')
            ->and($srEqStream->current()?->pos)->toBe($srEqPos + 2)
            ->and($srEqStream->isClosingAngle())->toBeFalse()
        ;

        $srEqStream->rollback($betweenSrEq);
        expect($srEqStream->current()?->text)->toBe('>')
            ->and($srEqStream->current()?->pos)->toBe($srEqPos + 1)
            ->and($srEqStream->isClosingAngle())->toBeTrue()
        ;

        $srEqStream->rollback($beforeSrEq);
        expect($srEqStream->current()?->id)->toBe(\T_SR_EQUAL)
            ->and($srEqStream->current()?->pos)->toBe($srEqPos)
        ;

        $tphp = <<<'TPHP'
<?php

type TopPair<T>=array{a: T, b: T};

class CompactBounds<T of list<int>=array, U of list<Box<int>>=list<Box<int>>>
{
    type LocalPair<A>=array{0: A, 1: A};

    public function take<V of Box<int>=Box<int>>(
        V $v,
        Closure<W of list<int>=array>(W): W $cb,
        TopPair<int> $p,
        LocalPair<string> $lp,
    ): V {
        $ge = 5 >= 3;
        $shift = 8;
        $shift >>= 1;

        return $v;
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/CompactGenericEquals.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('@template T of list<int> = array')
            ->and($php)->toContain('@template U of list<Box<int>> = list<Box<int>>')
            ->and($php)->toContain('@phpstan-type LocalPair<A> array{0: A, 1: A}')
            ->and($php)->toContain('@phpstan-type TopPair<T> array{a: T, b: T}')
            ->and($php)->toContain('@template V of Box<int> = Box<int>')
            ->and($php)->toContain('@param Closure<W of list<int> = array>(W): W $cb')
            ->and($php)->toContain('$ge = 5 >= 3;')
            ->and($php)->toContain('$shift >>= 1;')
        ;
    });
});
