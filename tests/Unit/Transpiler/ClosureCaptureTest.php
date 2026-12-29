<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Lsp\UnusedTemplateChecker;
use TypePHP\Lang\Internal\Transpiler\Transpiler;

describe('Transpiler: Multi-Line Auto-Capturing Short Closures (fn (...) { ... })', function () {
    test('captures outer variables by value with zero line drift, respecting return types, generics, static, and by-ref', function () {
        $tphp = <<<'TPHP'
<?php

function run(string $prefix, int $base): array
{
    $greet = fn (non-empty-string $name): non-empty-string {
        $msg = $prefix . $name;

        return $msg;
    };

    $add = static fn (int $n): int {
        return $n + $base;
    };

    $pure = fn (int $x): int {
        $double = $x * 2;

        return $double;
    };

    $id = fn<T>(T $v): T {
        return $v;
    };

    $shape = fn (int $x): array{val: int} {
        return ['val' => $x + $base];
    };

    return [$greet('Ada'), $add(5), $pure(3), $id('ok'), $shape(1)];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/MultiFn.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @param non-empty-string $name @return non-empty-string */ function (string $name) use ($prefix): string {')
            ->and($php)->toContain('static function (int $n) use ($base): int {')
            ->and($php)->toContain('function (int $x): int {')
            ->and($php)->not()->toContain('use ($double)')
            ->and($php)->toContain('/** @template T @param T $v @return T */ function(mixed $v): mixed {')
            ->and($php)->toContain('/** @return array{val: int} */ function (int $x) use ($base): array {')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);
        expect(run('Hi, ', 10))->toBe(['Hi, Ada', 15, 6, 'ok', ['val' => 11]]);
    });

    test('handles nested fn bubbling, nested long function isolation, $this, superglobals, foreach, catch, destructuring, and interpolation', function () {
        $tphp = <<<'TPHP'
<?php

class CaptureHost
{
    public string $tag = 'host';

    public function build(int $a, int $b, string $prop): Closure
    {
        $items = [1, 2];

        return fn (int $c): Closure {
            return fn (int $d): array {
                $local = $a + $b + $c + $d;
                $sum = 0;
                foreach ($items as $item) {
                    $sum += $item;
                }
                try {
                    [$first, $second] = [$local, $sum];
                } catch (\Throwable $e) {
                    $first = 0;
                    $second = 0;
                }

                $isolated = function () {
                    return $_SERVER['REQUEST_METHOD'] ?? '';
                };

                $text = "{$this->tag}:{$this->$prop}";

                return ['first' => $first, 'second' => $second, 'text' => $text];
            };
        };
    }
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/NestedFn.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('function (int $c) use ($a, $b, $items, $prop): Closure {')
            ->and($php)->toContain('function (int $d) use ($a, $b, $c, $items, $prop): array {')
            ->and(substr_count($php, ' use ('))->toBe(2)
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);
        $host = new CaptureHost();
        $res = ($host->build(1, 2, 'tag')(3))(4);
        expect($res)->toBe(['first' => 10, 'second' => 3, 'text' => 'host:host']);
    });

    test('does not emit spurious use() for conditional locals or undefined typos, supports body type aliases, and rejects explicit use()', function () {
        $tphp = <<<'TPHP'
<?php

function safeCond(bool $ok, string $prefix): ?string
{
    $fn = fn (Row $row): ?string {
        type Row = array{name: non-empty-string};
        if ($ok) {
            $result = $prefix . $row['name'];

            return $result;
        }

        return null;
    };

    return $fn(['name' => 'Ada']);
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/SafeCond.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('/** @param Row $row @phpstan-type Row array{name: non-empty-string} */ function (array $row) use ($ok, $prefix): ?string {')
            ->and(substr_count($php, ' use ('))->toBe(1)
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        expect(static fn () => Transpiler::transpile(
            "<?php\n\$f = fn (int \$x) use (\$y): int { return \$x; };\n",
            'src/BadUse.tphp',
        ))->toThrow(TranspileError::class, 'Explicit `use (...)` is not allowed');
    });

    test('maintains parity across Formatter, GenericArityChecker, and UnusedTemplateChecker', function () {
        $src = <<<'TPHP'
<?php

class Plain {}

$f = fn<T>(Plain<int> $x): int {
    return 1;
};
TPHP;

        $formatted = Formatter::format($src, 'src/ParityFn.tphp');
        expect($formatted)->toContain('$f = fn<T>(Plain<int> $x): int {')
            ->and(Formatter::format($formatted, 'src/ParityFn.tphp'))->toBe($formatted)
        ;

        expect(GenericArityChecker::check($src, 'src/ParityFn.tphp'))->toHaveCount(1)
            ->and(UnusedTemplateChecker::check($src))->toHaveCount(1)
        ;
    });

    test('does not capture shadowed typed local declarations inside multi-line fn closures while still capturing RHS and conditional reads', function () {
        $tphp = <<<'TPHP'
<?php

function typedLocalsInFn(bool $flag): array
{
    $count = 10;
    $other = 20;
    $extra = 30;
    $box = 'outer';
    $cb = 'outer';
    $cls = 'outer';
    $union = 'outer';
    $prefix = 'v';
    $rhsSeed = 7;
    $condVal = 99;

    $shadowed = fn (): array {
        positive-int $count = 5;
        int $other, $extra;
        $other = 6;
        $extra = 8;
        Box<int> $box = new Box<int>(1);
        (int) => int $cb = fn (int $n): int => $n;
        class-string $cls = \stdClass::class;
        (int|string) $union = 'ok';
        positive-int $derived = $rhsSeed + 1;

        return [$prefix, $count, $other, $extra, $box, $cb, $cls, $union, $derived];
    };

    $selfRead = fn (): int {
        positive-int $count = $count + 1;

        return $count;
    };

    $conditional = fn (): int {
        if ($flag) {
            positive-int $condVal = 1;
        }

        return $condVal;
    };

    $nested = fn (): \Closure {
        return fn (): int {
            positive-int $count = 3;

            return $count;
        };
    };

    return [$shadowed, $selfRead, $conditional, $nested];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/TypedLocalFn.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('$shadowed = function () use ($rhsSeed, $prefix): array {')
            ->and($php)->not()->toContain('use ($count,')
            ->and($php)->toContain('$selfRead = function () use ($count): int {')
            ->and($php)->toContain('$conditional = function () use ($flag, $condVal): int {')
            ->and($php)->toContain("\$nested = function (): \\Closure {\n        return function (): int {")
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;
    });

    test('excludes the LHS variable itself when assigning static fn or attributed fn closures while still capturing prior outer variables', function () {
        $tphp = <<<'TPHP'
<?php

function selfAssignStatic(int $step): array
{
    $recursive = static fn (int $n): int {
        if ($n <= 0) {
            return 0;
        }

        return $n + $step + $recursive($n - 1);
    };

    $attributed = #[MyAttr] static fn (int $n): int {
        return $n + $step + $attributed($n - 1);
    };

    $nested = fn (): \Closure {
        $inner = static fn (): mixed {
            return [$step, $inner];
        };

        return $inner;
    };

    $existing = 42;
    $existing = static fn (): int {
        return $existing;
    };

    return [$recursive, $attributed, $nested, $existing];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/StaticFnSelf.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('$recursive = static function (int $n) use ($step): int {')
            ->and($php)->not()->toContain('use ($step, $recursive)')
            ->and($php)->toContain('$attributed = #[MyAttr] static function (int $n) use ($step): int {')
            ->and($php)->not()->toContain('use ($step, $attributed)')
            ->and($php)->toContain('$inner = static function () use ($step): mixed {')
            ->and($php)->not()->toContain('use ($step, $inner)')
            ->and($php)->toContain('$existing = static function () use ($existing): int {')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        $completionSrc = <<<'TPHP'
<?php

$step = 1;
$selfFn = static fn () {
    echo $s
};
TPHP;

        $cursorOffset = CompletionEnricher::utf16PositionToByteOffset($completionSrc, 4, 11);
        $items = CompletionEnricher::shortClosureOuterVariableCompletions($completionSrc, $cursorOffset, 4, 11);

        expect(array_column($items, 'label'))->toBe(['$step']);

        $nestedCompletionSrc = <<<'TPHP'
<?php

$outer = fn () {
    $seed = 1;
    $selfInner = static fn () {
        echo $s
    };
};
TPHP;

        $nestedOffset = CompletionEnricher::utf16PositionToByteOffset($nestedCompletionSrc, 5, 15);
        $nestedItems = CompletionEnricher::shortClosureOuterVariableCompletions($nestedCompletionSrc, $nestedOffset, 5, 15);

        expect(array_column($nestedItems, 'label'))->toBe(['$seed']);
    });

    test('captures parameters and outer variables across single-expression fn => nesting multi-line fn {} closures and LSP completions', function () {
        $tphp = <<<'TPHP'
<?php

function mixedArrowNesting(int $outer): array
{
    $twoLevel = fn (int $a): Closure => fn (int $b): int {
        return $a + $b + $outer;
    };

    $threeLevel = fn (int $a): Closure {
        return fn (int $b): Closure => fn (int $c): int {
            return $outer + $a + $b + $c;
        };
    };

    $shorthand = <T>(T $val): Closure => fn (): T {
        return $val;
    };

    return [$twoLevel, $threeLevel, $shorthand];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/MixedArrowNest.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($php)->toContain('fn (int $a): Closure => function (int $b) use ($a, $outer): int {')
            ->and($php)->toContain('$threeLevel = function (int $a) use ($outer): Closure {')
            ->and($php)->toContain('return fn (int $b): Closure => function (int $c) use ($outer, $a, $b): int {')
            ->and($php)->toContain('fn (mixed $val): Closure =>')
            ->and($php)->toContain('function () use ($val): mixed {')
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);
        [$two, $three, $short] = mixedArrowNesting(100);
        expect($two(10)(5))->toBe(115)
            ->and($three(10)(20)(3))->toBe(133)
            ->and($short('ok')())->toBe('ok')
        ;

        $lspSrc = <<<'TPHP'
<?php

function probe(int $outer): void
{
    $f = fn (int $alpha): Closure => fn () {
        echo $
    };
    $after = fn () {
        echo $
    };
}
TPHP;

        $insideLabels = array_column(
            CompletionEnricher::shortClosureOuterVariableCompletions(
                $lspSrc,
                CompletionEnricher::utf16PositionToByteOffset($lspSrc, 5, 14),
                5,
                14,
            ),
            'label',
        );
        $afterLabels = array_column(
            CompletionEnricher::shortClosureOuterVariableCompletions(
                $lspSrc,
                CompletionEnricher::utf16PositionToByteOffset($lspSrc, 8, 14),
                8,
                14,
            ),
            'label',
        );

        expect($insideLabels)->toContain('$outer')
            ->and($insideLabels)->toContain('$alpha')
            ->and($afterLabels)->toContain('$outer')
            ->and($afterLabels)->not()->toContain('$alpha')
        ;
    });

    test('does not spuriously capture parameters of nested shorthand generic arrows while still bubbling outer reads and defaults', function () {
        $tphp = <<<'TPHP'
<?php

function shorthandArrowInFn(int $x, int $y, int $def, int $outer, int $a, int $b): array
{
    $before = <T>(T $onlyParam): T => $onlyParam;

    $assigned = fn (): Closure {
        $id = <T>(T $x): T => $x + $outer;

        return $id;
    };

    $typedWithDefault = fn (): Closure {
        Closure $fn = <T>(T $x = 70): T => $x + $def;

        return $fn;
    };

    $returnedStatic = fn (): Closure {
        return static <T>(T $x): T => $x + $outer;
    };

    $returnedUnspaced = fn (): Closure {
        return static<T>(T $x): T => $x;
    };

    $curried = fn (): Closure {
        return <T>(T $x): Closure => <U>(U $y): array => [$x, $y, $outer];
    };

    $nestedMulti = fn (): Closure {
        return <T>(T $x): Closure => fn (int $y): array {
            return [$x, $y, $outer];
        };
    };

    $noLeakFromPrior = fn (): int {
        return $onlyParam;
    };

    $stillCapturesComparison = fn (): bool {
        return $a < ($b) && $x < ($y);
    };

    return [
        $assigned,
        $typedWithDefault,
        $returnedStatic,
        $returnedUnspaced,
        $curried,
        $nestedMulti,
        $noLeakFromPrior,
        $stillCapturesComparison,
    ];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/ShorthandArrowCapture.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('$assigned = function () use ($outer): Closure {')
            ->and($php)->toContain('$typedWithDefault = function () use ($def): Closure {')
            ->and($php)->toContain('$returnedStatic = function () use ($outer): Closure {')
            ->and($php)->toContain('$returnedUnspaced = function (): Closure {')
            ->and($php)->toContain('$curried = function () use ($outer): Closure {')
            ->and($php)->toContain('$nestedMulti = function () use ($outer): Closure {')
            ->and($php)->toContain('function (int $y) use ($x, $outer): array {')
            ->and($php)->toContain('$noLeakFromPrior = function (): int {')
            ->and($php)->toContain('$stillCapturesComparison = function () use ($a, $b, $x, $y): bool {')
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);

        [$assigned, $typedWithDefault, $returnedStatic, $returnedUnspaced, $curried, $nestedMulti, , $cmp] = shorthandArrowInFn(10, 20, 77, 100, 1, 2);

        expect($assigned()(5))->toBe(105)
            ->and($typedWithDefault()())->toBe(147)
            ->and($returnedStatic()(6))->toBe(106)
            ->and($returnedUnspaced()(9))->toBe(9)
            ->and($curried()(1)(2))->toBe([1, 2, 100])
            ->and($nestedMulti()(3)(4))->toBe([3, 4, 100])
            ->and($cmp())->toBeTrue()
        ;
    });

    test('captures anonymous class constructor arguments without leaking class body variables across return, assignment, arrow, attribute, foreach, and keyword-member contexts', function () {
        $tphp = <<<'TPHP'
<?php

#[Attribute]
final class AnonCaptureAttr {}

readonly class AnonCaptureBase<T> {}

function makeNamedArgProbe(int $class, int $trait): int
{
    return $class + $trait;
}

class KeywordMemberHost
{
    public function class(int $v): int
    {
        return $v;
    }
}

function anonClassCaptures(int $outer, int $second, int $leak, KeywordMemberHost $host): array
{
    $returnedAnon = fn (): object {
        return new class($outer) {
            public function __construct(public int $v) {}

            public function bodyOnly(): int
            {
                return $leak;
            }
        };
    };

    $assignedAnon = fn (): object {
        $obj = new class($outer) {
            public function __construct(public int $v) {}

            public function bodyOnly(): int
            {
                return $leak;
            }
        };

        return $obj;
    };

    $typedLocalAnon = fn (): object {
        object $obj = new #[AnonCaptureAttr] readonly class($outer) extends AnonCaptureBase<array{id: int}> {
            public function __construct(public int $v) {}

            public function bodyOnly(): int
            {
                return $leak;
            }
        };

        return $obj;
    };

    $nestedAnonInCtor = fn (): object {
        return new class(
            new class($outer) {
                public function __construct(public int $inner) {}

                public function bodyOnly(): int
                {
                    return $leak;
                }
            },
            $second,
        ) {
            public function __construct(public object $child, public int $extra) {}

            public function bodyOnly(): int
            {
                return $leak;
            }
        };
    };

    $arrowAnon = fn (): Closure {
        return fn (): object => new #[AnonCaptureAttr] class($outer) {
            public function __construct(public int $v) {}

            public function bodyOnly(): int
            {
                return $leak;
            }
        };
    };

    $ctorClosure = fn (): object {
        return new class(fn (): int {
            return $outer + $second;
        }) {
            public function __construct(public Closure $cb) {}

            public function makeAdder(int $step): Closure
            {
                return fn (int $n): int {
                    return $step + $n;
                };
            }

            public function bodyOnly(): int
            {
                return $leak;
            }
        };
    };

    $foreachAnon = fn (): int {
        $sum = 0;
        foreach (new class($outer, $second) implements IteratorAggregate {
            public function __construct(private int $a, private int $b) {}

            public function getIterator(): Traversable
            {
                $unused = $leak ?? 0;

                return new ArrayIterator([$this->a, $this->b]);
            }
        } as $n) {
            $sum += $n;
        }

        return $sum;
    };

    $keywordCalls = fn (): array {
        return [
            $host->class($outer),
            $host?->class($second),
            makeNamedArgProbe(class: $outer, trait: $second),
        ];
    };

    $ctorSeedAssigned = new class($seed = 5, fn (): int {
        return $seed + 1;
    }) {
        public function __construct(public int $seed, public Closure $cb) {}
    };

    return [
        $returnedAnon,
        $assignedAnon,
        $typedLocalAnon,
        $nestedAnonInCtor,
        $arrowAnon,
        $ctorClosure,
        $foreachAnon,
        $keywordCalls,
        $ctorSeedAssigned,
    ];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/AnonClassCapture.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('$returnedAnon = function () use ($outer): object {')
            ->and($php)->toContain('$assignedAnon = function () use ($outer): object {')
            ->and($php)->toContain('$typedLocalAnon = function () use ($outer): object {')
            ->and($php)->toContain('$nestedAnonInCtor = function () use ($outer, $second): object {')
            ->and($php)->toContain('$arrowAnon = function () use ($outer): Closure {')
            ->and($php)->toContain('$ctorClosure = function () use ($outer, $second): object {')
            ->and($php)->toContain('return new class(function () use ($outer, $second): int {')
            ->and($php)->toContain('return function (int $n) use ($step): int {')
            ->and($php)->toContain('$foreachAnon = function () use ($outer, $second): int {')
            ->and($php)->toContain('$keywordCalls = function () use ($host, $outer, $second): array {')
            ->and($php)->toContain('new class($seed = 5, function () use ($seed): int {')
            ->and($php)->not()->toContain('use ($leak')
            ->and($php)->not()->toContain(', $leak)')
        ;

        $exec = preg_replace('/^<\?php\b/', '', $php) ?? $php;
        eval($exec);

        [
            $returnedAnon,
            $assignedAnon,
            $typedLocalAnon,
            $nestedAnonInCtor,
            $arrowAnon,
            $ctorClosure,
            $foreachAnon,
            $keywordCalls,
            $ctorSeedAssigned,
        ] = anonClassCaptures(10, 20, 999, new KeywordMemberHost());

        $nested = $nestedAnonInCtor();
        $withClosure = $ctorClosure();

        expect($returnedAnon()->v)->toBe(10)
            ->and($assignedAnon()->v)->toBe(10)
            ->and($typedLocalAnon()->v)->toBe(10)
            ->and($nested->child->inner)->toBe(10)
            ->and($nested->extra)->toBe(20)
            ->and($arrowAnon()()->v)->toBe(10)
            ->and(($withClosure->cb)())->toBe(30)
            ->and(($withClosure->makeAdder(7))(3))->toBe(10)
            ->and($foreachAnon())->toBe(30)
            ->and($keywordCalls())->toBe([10, 20, 30])
            ->and(($ctorSeedAssigned->cb)())->toBe(6)
        ;
    });

    test('avoids spurious captures on for-loop initializers, chained assignments, and block-local writes while preserving genuine outer reads', function () {
        $tphp = <<<'TPHP'
<?php

function loopCaptures(int $i, int $j, int $limit, int $start, int $acc, bool $flag, int $a, int $b, int $tmp): array
{
    $basicFor = fn (): int {
        $sum = 0;
        for ($i = 0; $i < $limit; $i++) {
            $sum += $i;
        }

        return $sum;
    };

    $multiInitFor = fn (): int {
        $sum = 0;
        for ($i = 0, $j = $start; $i < $limit; $i++, $j++) {
            $sum += $i + $j;
        }

        return $sum;
    };

    $readsOuterInInit = fn (): int {
        $sum = 0;
        for ($i = $i + 1; $i < $limit; $i++) {
            $sum += $i;
        }

        return $sum;
    };

    $emptyInitFor = fn (): int {
        $sum = 0;
        for (; $i < $limit; $i++) {
            $sum += $i;
        }

        return $sum;
    };

    $nestedForNotLeaked = fn (): int {
        if ($flag) {
            for ($i = 0; $i < $limit; $i++) {
                $acc += $i;
            }
        }

        return $acc;
    };

    $bracelessNestedFor = fn (): int {
        if ($flag) {
            for ($i = 0; $i < $limit; $i++)
                $acc += $i;
        }

        return $acc;
    };

    $nestedForReadAfter = fn (): int {
        if ($flag) {
            for ($i = 0; $i < $limit; $i++) {
                $acc += $i;
            }
        }

        return $i;
    };

    $chainedAssign = fn (): int {
        $a = $b = 1;

        return $a + $b;
    };

    $blockLocal = fn (): int {
        if ($flag) {
            $tmp = $start + 1;

            return $tmp;
        }

        return 0;
    };

    $condOverwriteReadAfter = fn (): int {
        if ($flag) {
            $tmp = 99;
        }

        return $tmp;
    };

    $switchCaseRead = fn (int $n): int {
        switch ($n) {
            case 1:
                $tmp = 10;

                return $tmp;
            case 2:
                return $tmp;
        }

        return 0;
    };

    return [
        $basicFor,
        $multiInitFor,
        $readsOuterInInit,
        $emptyInitFor,
        $nestedForNotLeaked,
        $bracelessNestedFor,
        $nestedForReadAfter,
        $chainedAssign,
        $blockLocal,
        $condOverwriteReadAfter,
        $switchCaseRead,
    ];
}
TPHP;

        $php = Transpiler::transpile($tphp, 'src/ForLoopCapture.tphp');

        expect(substr_count($php, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and(StreamWrapper::getParser()->parse($php))->not()->toBeNull()
            ->and($php)->toContain('$basicFor = function () use ($limit): int {')
            ->and($php)->toContain('$multiInitFor = function () use ($start, $limit): int {')
            ->and($php)->toContain('$nestedForNotLeaked = function () use ($flag, $limit, $acc): int {')
            ->and($php)->toContain('$bracelessNestedFor = function () use ($flag, $limit, $acc): int {')
            ->and($php)->toContain('$nestedForReadAfter = function () use ($flag, $limit, $acc, $i): int {')
            ->and($php)->toContain('$chainedAssign = function (): int {')
            ->and($php)->toContain('$blockLocal = function () use ($flag, $start): int {')
            ->and($php)->toContain('$readsOuterInInit = function () use ($i, $limit): int {')
            ->and($php)->toContain('$emptyInitFor = function () use ($i, $limit): int {')
            ->and($php)->toContain('$condOverwriteReadAfter = function () use ($flag, $tmp): int {')
            ->and($php)->toContain('$switchCaseRead = function (int $n) use ($tmp): int {')
        ;
    });
});
