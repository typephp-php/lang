<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\Lang\SourceMap;

describe('TDD Priority 3: Docblocks, Top-Level Generic Callables, Var-Var FCC, SourceMap Nesting, Formatter & Cycles', function () {
    afterEach(function () {
        Lang::reset();
        GenericArityChecker::reset();
    });

    test('1. DocblockMerger and TphpSyntax do not split on @ inside tag prose descriptions or quoted shape literals', function () {
        $tphp = <<<'TPHP'
<?php

/**
 * @param string $msg Describes the @return behavior
 */
function logMessage(string $msg): positive-int
{
    return 1;
}

/**
 * @param array{msg: 'a @return b'} $row
 */
function shapedMessage(array{msg: 'a @return b'} $row): positive-int
{
    return 1;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/DocProse.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and(substr_count($php, '@return positive-int'))->toBe(2)
        ;

        $doc = <<<'DOC'
/**
 * @param string $msg Mentions @return behavior and 'a @template X'
 * @phpstan-param list<T> $items @phpstan-return U
 * @var array{note: 'see @var int'} $row
 * @typephp-ignore @param non-empty-string $name
 */
DOC;

        expect(TphpSyntax::extractNormalizedDocTags($doc))->toBe([
            ['tag' => '@param', 'body' => "string \$msg Mentions @return behavior and 'a @template X'"],
            ['tag' => '@param', 'body' => 'list<T> $items'],
            ['tag' => '@return', 'body' => 'U'],
            ['tag' => '@var', 'body' => "array{note: 'see @var int'} \$row"],
            ['tag' => '@typephp-ignore', 'body' => ''],
            ['tag' => '@param', 'body' => 'non-empty-string $name'],
        ]);
    });

    test('2. expandFileAliasesForTopLevel preserves generic callable template binders that shadow top-level type aliases', function () {
        $tphp = <<<'TPHP'
<?php

type T = positive-int;
type Row = array{id: positive-int};

Closure<T>(T, Row): T $fn = fn<T>(T $x, Row $r): T => $x;
callable<T of object>(T): list<T> $cb = fn<T of object>(T $x): array => [$x];
T $direct = 42;
TPHP;

        $php = Transpiler::transpile($tphp, 'src/TopCallableShadow.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('/** @var Closure<T>(T, array{id: positive-int}): T $fn */ $fn =')
            ->and($php)->toContain('/** @var callable<T of object>(T): list<T> $cb */ $cb =')
            ->and($php)->toContain('/** @var positive-int $direct */ $direct = 42;')
        ;
    });

    test('3. first-class callable lowering handles variable-variable receivers ($$var and $$$var) with eager receiver binding', function () {
        $ns = 'P3Fcc_' . bin2hex(random_bytes(3));
        $tphp = <<<TPHP
<?php

namespace {$ns};

class Mapper
{
    public function __construct(public string \$tag) {}

    public function map<T>(T \$v): string
    {
        return \$this->tag . ':' . (string) \$v;
    }
}

function makeVarVarFcc(): array
{
    \$target = new Mapper('first');
    \$other = new Mapper('second');
    \$var = 'target';
    \$ptr = 'var';

    \$a = \$\$var->map<int>(...);
    \$b = \$\$\$ptr->map<string>(...);

    \$var = 'other';

    return [\$a(1), \$b('ok')];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/VarVarFcc.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('(static fn (mixed $__tphpRecv): \Closure => static fn (mixed ...$__tphpArgs): mixed => $__tphpRecv-> /** @template-bind <int> */ map(...$__tphpArgs))($$var);')
            ->and($php)->toContain('(static fn (mixed $__tphpRecv): \Closure => static fn (mixed ...$__tphpArgs): mixed => $__tphpRecv-> /** @template-bind <string> */ map(...$__tphpArgs))($$$ptr);')
        ;

        eval(preg_replace('/^<\?php\b/', '', $php) ?? $php);
        expect(($ns . '\\makeVarVarFcc')())->toBe(['first:1', 'first:ok']);
    });

    test('4. SourceMap resolves enclosing outer relocations even when inner relocations precede the queried offset', function () {
        $source = str_repeat('a', 60);
        $generated = str_repeat('b', 160);
        $segments = [
            ['srcStart' => 10, 'srcEnd' => 50, 'genStart' => 10, 'genEnd' => 10],
            ['srcStart' => 55, 'srcEnd' => 55, 'genStart' => 100, 'genEnd' => 140],
        ];
        $relocations = [
            ['srcStart' => 10, 'srcEnd' => 50, 'genStart' => 100, 'genEnd' => 140],
            ['srcStart' => 20, 'srcEnd' => 30, 'genStart' => 110, 'genEnd' => 120],
            ['srcStart' => 40, 'srcEnd' => 45, 'genStart' => 130, 'genEnd' => 135],
        ];

        $map = SourceMap::fromSegments($source, $generated, $segments, $relocations);

        expect($map->toGeneratedOffset(48))->toBe(138)
            ->and($map->toGeneratedOffset(35))->toBe(125)
            ->and($map->toSourceOffset(138))->toBe(48)
            ->and($map->toSourceOffset(125))->toBe(35)
            ->and($map->findRelocationContaining(136, 139))->toBe($relocations[0])
            ->and($map->findRelocationContaining(122, 128))->toBe($relocations[0])
            ->and($map->findRelocationContaining(112, 118))->toBe($relocations[1])
        ;
    });

    test('5. Formatter formats cast-token arrow-callable return types and ClassPropertySorter handles shapes in method headers', function () {
        $dirtyCastReturn = <<<'TPHP'
<?php

function make():(int)=>positive-int|null
{
    return fn(int $x):int=>$x;
}

function makeShort():(int)=>non-empty-string|null=>fn(int $x):string=>(string)$x;
TPHP;

        $formatted = Formatter::format($dirtyCastReturn, 'src/CastArrowRet.tphp');

        expect($formatted)->not()->toBe($dirtyCastReturn)
            ->and($formatted)->toContain('function make(): (int) => positive-int|null')
            ->and($formatted)->toContain('function makeShort(): (int) => non-empty-string|null => fn(int $x): string => (string) $x;')
            ->and(Formatter::format($formatted, 'src/CastArrowRet.tphp'))->toBe($formatted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($formatted, 'src/CastArrowRet.tphp')))->not()->toBeNull()
        ;

        $shapeMethodClass = <<<'TPHP'
<?php

class ShapeHeaderHost
{
    public function map<T of array{a: int}>(T $x): T
    {
        return $x;
    }

    public function transition(): void mutates Box<array{s: 'ok'}> {}

    private int $z = 1;

    public int $a = 2;
}
TPHP;

        $sortOpts = new FormatOptions(sortProperties: ['public', 'protected', 'private']);
        $sorted = Formatter::format($shapeMethodClass, 'src/ShapeHeaderHost.tphp', options: $sortOpts);

        expect((int) strpos($sorted, 'public int $a = 2;'))
            ->toBeLessThan((int) strpos($sorted, 'private int $z = 1;'))
            ->and(Formatter::format($sorted, 'src/ShapeHeaderHost.tphp', options: $sortOpts))->toBe($sorted)
            ->and(StreamWrapper::getParser()->parse(Transpiler::transpile($sorted, 'src/ShapeHeaderHost.tphp')))->not()->toBeNull()
        ;
    });

    test('6. supports pure-closure across TypeParser, Transpiler, GenericArityChecker, and CompletionEnricher', function () {
        $tphp = <<<'TPHP'
<?php

function runPure(
    pure-closure(positive-int): non-empty-string $cb,
    pure-closure<T>(T): T $gen,
    pure-closure $raw,
    pure-closure(int): pure-closure(string): bool $nested,
): pure-closure(int): int {
    return fn (int $x): int => $x;
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/PureClosure.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('@param pure-closure(positive-int): non-empty-string $cb')
            ->and($php)->toContain('@param pure-closure<T>(T): T $gen')
            ->and($php)->toContain('@param pure-closure $raw')
            ->and($php)->toContain('@param pure-closure(int): (pure-closure(string): bool) $nested')
            ->and($php)->toContain('@return pure-closure(int): int')
            ->and($php)->toContain('\Closure $cb')
            ->and($php)->toContain('\Closure $gen')
            ->and($php)->toContain('\Closure $raw')
            ->and($php)->toContain('\Closure $nested')
            ->and($php)->toContain('): \Closure {')
            ->and(GenericArityChecker::check($tphp, 'src/PureClosure.tphp'))->toBe([])
            ->and(array_column(CompletionEnricher::builtinTypeCompletionItems('pure'), 'label'))->toContain('pure-closure')
        ;

        $badPure = "<?php\n\nfunction bad(pure-closure<int> \$cb): void {}\n";
        $warnings = GenericArityChecker::check($badPure, 'src/BadPureClosure.tphp');
        expect($warnings)->toHaveCount(1)
            ->and($warnings[0]['code'])->toBe('non_generic_type_arguments')
        ;
    });

    test('7. rejects degenerate cyclic generic type aliases while keeping productive recursive generic aliases valid', function () {
        foreach (
            [
                "<?php\ntype Loop<T> = Loop<T>;\n",
                "<?php\ntype MutualA<T> = MutualB<T>;\ntype MutualB<T> = MutualA<T>;\n",
                "<?php\nclass C {\n    type A<T> = ?B<int>|string;\n    type B<U> = (A<U>);\n}\n",
            ] as $cyclic
        ) {
            try {
                Transpiler::transpile($cyclic, 'src/CyclicGeneric.tphp');
                expect(false)->toBeTrue("Expected cyclic_type_alias for:\n{$cyclic}");
            } catch (TranspileError $e) {
                expect($e->errorCode)->toBe('cyclic_type_alias', "Wrong code for:\n{$cyclic}\nMessage: {$e->getMessage()}");
            }
        }

        $productive = <<<'TPHP'
<?php

type TreeNode<T> = array{value: T, children: list<TreeNode<T>>};
type RecList<T> = list<RecList<T>>;
type Boxed<T> = Box<Boxed<T>>;
type Wrapper<T> = array{v: T};
type Node = Wrapper<Node>;
type AliasOf<T> = T;
type Wrapped = AliasOf<int>;

function useRecursive(TreeNode<int> $t, RecList<string> $r, Boxed<int> $b, Node $n, Wrapped $w): void {}
TPHP;

        $res = Lang::transpileWithMap($productive, 'src/ProductiveGeneric.tphp', tolerant: true, lspMode: true);
        expect($res->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($res->code))->not()->toBeNull()
        ;
    });
});
