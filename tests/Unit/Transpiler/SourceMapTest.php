<?php

declare(strict_types=1);

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Lang;
use TypePHP\Lang\SourceMap;
use TypePHP\Lang\TranspileResult;

describe('SourceMap, transpileWithMap() & Tolerant IDE Transpilation', function () {
    test('maps byte offsets and 0-based LSP positions bidirectionally across docblock insertions, generic removals, and type lowering', function () {
        $tphp = <<<'TPHP'
<?php

function id<T>(T $x): T
{
    positive-int $count = 42;

    return $x;
}
TPHP;

        $result = Lang::transpileWithMap($tphp, 'src/Id.tphp');

        expect($result)->toBeInstanceOf(TranspileResult::class)
            ->and($result->sourceMap)->toBeInstanceOf(SourceMap::class)
            ->and($result->hasErrors())->toBeFalse()
            ->and($result->diagnostics)->toBe([])
            ->and($result->code)->toBe(Lang::transpile($tphp, 'src/Id.tphp'))
        ;

        $map = $result->sourceMap;

        $tphpLines = explode("\n", $tphp);
        $phpLines = explode("\n", $result->code);

        $srcFnCol = (int) strpos($tphpLines[2], 'function');
        $genFnCol = (int) strpos($phpLines[2], 'function');
        $srcIdCol = (int) strpos($tphpLines[2], 'id');
        $genIdCol = (int) strpos($phpLines[2], 'id(');
        $srcVarCol = (int) strpos($tphpLines[2], '$x');
        $genVarCol = (int) strpos($phpLines[2], '$x)');

        expect($map->toGeneratedPosition(2, $srcFnCol))->toBe(['line' => 2, 'column' => $genFnCol])
            ->and($map->toGeneratedPosition(2, $srcIdCol))->toBe(['line' => 2, 'column' => $genIdCol])
            ->and($map->toGeneratedPosition(2, $srcVarCol))->toBe(['line' => 2, 'column' => $genVarCol])
            ->and($map->toSourcePosition(2, $genFnCol))->toBe(['line' => 2, 'column' => $srcFnCol])
            ->and($map->toSourcePosition(2, $genIdCol))->toBe(['line' => 2, 'column' => $srcIdCol])
            ->and($map->toSourcePosition(2, $genVarCol))->toBe(['line' => 2, 'column' => $srcVarCol])
            ->and($map->toSourcePosition(2, 5))->toBe(['line' => 2, 'column' => $srcFnCol])
        ;

        $srcCountCol = (int) strpos($tphpLines[4], '$count');
        $genCountCol = (int) strpos($phpLines[4], '$count = 42');
        expect($map->toGeneratedPosition(4, $srcCountCol))->toBe(['line' => 4, 'column' => $genCountCol])
            ->and($map->toSourcePosition(4, $genCountCol))->toBe(['line' => 4, 'column' => $srcCountCol])
        ;

        $srcRetCol = (int) strpos($tphpLines[6], '$x');
        expect($map->toGeneratedPosition(6, $srcRetCol))->toBe(['line' => 6, 'column' => $srcRetCol])
            ->and($map->toSourcePosition(6, $srcRetCol))->toBe(['line' => 6, 'column' => $srcRetCol])
        ;

        expect($map->toGeneratedOffset(-10))->toBe(0)
            ->and($map->toSourceOffset(-10))->toBe(0)
            ->and($map->toGeneratedOffset(999999))->toBe(\strlen($result->code))
            ->and($map->toSourceOffset(999999))->toBe(\strlen($tphp))
        ;
    });

    test('maps offsets accurately when prepend() and add() stack multiple insertions at the same offset', function () {
        $tphp = <<<'TPHP'
<?php

$f = makeBox<int>()->map<string>(...);
TPHP;

        $result = Lang::transpileWithMap($tphp, 'src/FccMap.tphp');
        $srcOffset = (int) strpos($tphp, 'makeBox');
        $genOffset = (int) strpos($result->code, 'makeBox');

        expect($result->sourceMap->toGeneratedOffset($srcOffset))->toBe($genOffset)
            ->and($result->sourceMap->toSourceOffset($genOffset))->toBe($srcOffset)
        ;
    });

    test('tolerant mode collects multiple TranspileErrors while still transpiling surrounding valid code with exact line preservation', function () {
        $tphp = <<<'TPHP'
<?php

declare(strict_types=0);

class Service<T>
{
    public positive-int $before = 1;

    public function broken(positive-in $bad): void
    {
        return;
    }

    public function valid(non-empty-string $name): T
    {
        class-strin $typo = stdClass::class;
        positive-int $ok = 5;

        return $name;
    }
}

function afterBroken<U>(U $val): U
{
    return $val;
}
TPHP;

        expect(static fn () => Lang::transpileWithMap($tphp, 'src/Broken.tphp'))
            ->toThrow(TranspileError::class, 'declare(strict_types=0) is not allowed')
        ;

        $result = Lang::transpileWithMap($tphp, 'src/Broken.tphp', tolerant: true);

        expect($result->hasErrors())->toBeTrue()
            ->and($result->diagnostics)->toHaveCount(3)
            ->and($result->diagnostics[0]->getLine())->toBe(3)
            ->and($result->diagnostics[0]->getMessage())->toContain('strict_types=0')
            ->and($result->diagnostics[1]->getLine())->toBe(9)
            ->and($result->diagnostics[1]->getMessage())->toContain("did you mean 'positive-int'?")
            ->and($result->diagnostics[2]->getLine())->toBe(16)
            ->and($result->diagnostics[2]->getMessage())->toContain("did you mean 'class-string'?")
            ->and(substr_count($result->code, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($result->code)->toContain('/** @template T */ class Service')
            ->and($result->code)->toContain('/** @var positive-int */ public int $before = 1;')
            ->and($result->code)->toContain('/** @param non-empty-string $name @return T */ public function valid(string $name): mixed')
            ->and($result->code)->toContain('/** @var positive-int $ok */ $ok = 5;')
            ->and($result->code)->toContain('/** @template U @param U $val @return U */ function afterBroken(mixed $val): mixed')
        ;

        $srcAfterOffset = (int) strpos($tphp, 'afterBroken');
        $genAfterOffset = (int) strpos($result->code, 'afterBroken');
        expect($result->sourceMap->toGeneratedOffset($srcAfterOffset))->toBe($genAfterOffset)
            ->and($result->sourceMap->toSourceOffset($genAfterOffset))->toBe($srcAfterOffset)
        ;
    });

    test('tolerant mode recovers cleanly from unclosed mid-typing generic syntax without infinite looping', function () {
        $tphp = <<<'TPHP'
<?php

class Box<T>
{
    public function ok(positive-int $x): int
    {
        $box = new Box<
        return $x;
    }
}
TPHP;

        $result = Lang::transpileWithMap($tphp, 'src/MidTyping.tphp', tolerant: true);

        expect($result->hasErrors())->toBeTrue()
            ->and($result->diagnostics)->toHaveCount(1)
            ->and($result->diagnostics[0]->getLine())->toBe(7)
            ->and($result->diagnostics[0]->getMessage())->toContain('Unclosed generic')
            ->and(substr_count($result->code, "\n"))->toBe(substr_count($tphp, "\n"))
            ->and($result->code)->toContain('/** @template T */ class Box')
            ->and($result->code)->toContain('/** @param positive-int $x */ public function ok(int $x): int')
        ;
    });

    test('maps non-empty range ends before deleted generic arguments while preserving full replaced type spans', function () {
        $tphp = <<<'TPHP'
<?php

class Box<T, U>
{
    public function take(positive-int $n): void {}
}
TPHP;

        $res = Lang::transpileWithMap($tphp, 'src/RangeEnd.tphp', tolerant: true, lspMode: true);
        $map = $res->sourceMap;
        $genLines = explode("\n", $res->code);

        $genBoxLine = (int) array_search('class Box', $genLines, true);
        expect($map->toSourcePosition($genBoxLine, 6, utf16: true))
            ->toBe(['line' => 2, 'column' => 6])
            ->and($map->toSourcePosition($genBoxLine, 9, utf16: true, isRangeEnd: true))
            ->toBe(['line' => 2, 'column' => 9])
            ->and($map->toSourcePosition($genBoxLine, 9, utf16: true, isRangeEnd: false))
            ->toBe(['line' => 2, 'column' => 15])
        ;

        $genMethodLine = null;
        foreach ($genLines as $idx => $lineText) {
            if (str_contains($lineText, 'public function take(')) {
                $genMethodLine = $idx;

                break;
            }
        }
        expect($genMethodLine)->not()->toBeNull();
        /** @var int $genMethodLine */
        $genIntStart = (int) strpos($genLines[$genMethodLine], 'take(int $n)') + 5;
        expect($map->toSourcePosition($genMethodLine, $genIntStart, utf16: true))
            ->toBe(['line' => 4, 'column' => 25])
            ->and($map->toSourcePosition($genMethodLine, $genIntStart + 3, utf16: true, isRangeEnd: true))
            ->toBe(['line' => 4, 'column' => 37])
        ;
    });

    test('preserves exact offset semantics across stacked insertions, adjacent deletions, isRangeEnd, and out-of-order relocations', function () {
        $source = str_repeat('a', 40);
        $generated = str_repeat('b', 55);
        $segments = [
            ['srcStart' => 10, 'srcEnd' => 10, 'genStart' => 10, 'genEnd' => 16],
            ['srcStart' => 10, 'srcEnd' => 10, 'genStart' => 16, 'genEnd' => 25],
            ['srcStart' => 10, 'srcEnd' => 15, 'genStart' => 25, 'genEnd' => 28],
            ['srcStart' => 20, 'srcEnd' => 25, 'genStart' => 33, 'genEnd' => 33],
            ['srcStart' => 25, 'srcEnd' => 25, 'genStart' => 33, 'genEnd' => 40],
        ];
        $relocations = [
            ['srcStart' => 30, 'srcEnd' => 35, 'genStart' => 11, 'genEnd' => 15],
            ['srcStart' => 21, 'srcEnd' => 24, 'genStart' => 34, 'genEnd' => 37],
        ];

        $map = SourceMap::fromSegments($source, $generated, $segments, $relocations);

        expect($map->toGeneratedOffset(0))->toBe(0)
            ->and($map->toGeneratedOffset(9))->toBe(9)
            ->and($map->toGeneratedOffset(10))->toBe(25)
            ->and($map->toGeneratedOffset(12))->toBe(27)
            ->and($map->toGeneratedOffset(14))->toBe(27)
            ->and($map->toGeneratedOffset(15))->toBe(28)
            ->and($map->toGeneratedOffset(20))->toBe(33)
            ->and($map->toGeneratedOffset(22))->toBe(35)
            ->and($map->toGeneratedOffset(24))->toBe(37)
            ->and($map->toGeneratedOffset(25))->toBe(40)
            ->and($map->toGeneratedOffset(31))->toBe(12)
            ->and($map->toSourceOffset(9))->toBe(9)
            ->and($map->toSourceOffset(12))->toBe(31)
            ->and($map->toSourceOffset(15, isRangeEnd: true))->toBe(35)
            ->and($map->toSourceOffset(20))->toBe(10)
            ->and($map->toSourceOffset(25))->toBe(10)
            ->and($map->toSourceOffset(28, isRangeEnd: true))->toBe(15)
            ->and($map->toSourceOffset(33, isRangeEnd: true))->toBe(20)
            ->and($map->toSourceOffset(33, isRangeEnd: false))->toBe(25)
            ->and($map->toSourceOffset(35))->toBe(22)
            ->and($map->toSourceOffset(40))->toBe(25)
            ->and($map->toSourceOffset(45))->toBe(30)
            ->and($map->isSyntheticInsertion(17, 22))->toBeTrue()
            ->and($map->isSyntheticInsertion(11, 15))->toBeFalse()
            ->and($map->isSyntheticInsertion(25, 28))->toBeFalse()
            ->and($map->findRelocationContaining(34, 37))->toBe($relocations[1])
        ;
    });

    test('scales logarithmically on large files with thousands of segments', function () {
        $segmentCount = 5000;
        $segments = [];
        $srcCursor = 0;
        $genCursor = 0;

        for ($i = 0; $i < $segmentCount; $i++) {
            $srcStart = $srcCursor + 10;
            $srcEnd = $srcStart + 12;
            $genStart = $genCursor + 10;
            $genEnd = $genStart + 3;

            $segments[] = [
                'srcStart' => $srcStart,
                'srcEnd' => $srcEnd,
                'genStart' => $genStart,
                'genEnd' => $genEnd,
            ];

            $srcCursor = $srcEnd;
            $genCursor = $genEnd;
        }

        $source = str_repeat('a', $srcCursor + 20);
        $generated = str_repeat('b', $genCursor + 20);
        $map = SourceMap::fromSegments($source, $generated, $segments);

        $started = hrtime(true);
        for ($i = 3000; $i < $segmentCount; $i++) {
            $seg = $segments[$i];
            $srcProbe = $seg['srcStart'] - 3;
            $genProbe = $seg['genStart'] - 3;

            expect($map->toGeneratedOffset($srcProbe))->toBe($genProbe)
                ->and($map->toSourceOffset($genProbe))->toBe($srcProbe)
            ;
        }
        $elapsedSeconds = (hrtime(true) - $started) / 1_000_000_000;

        expect($elapsedSeconds)->toBeLessThan(0.15);
    });
});
