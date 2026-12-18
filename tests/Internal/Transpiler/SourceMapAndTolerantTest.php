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

        // Line 2 (0-based): `function id<T>(T $x): T`
        // Generated line 2: `/** @template T @param T $x @return T */ function id(mixed $x): mixed`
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
            // Hovering inside the inserted `/** @template ... */` docblock maps back to start of `function`
            ->and($map->toSourcePosition(2, 5))->toBe(['line' => 2, 'column' => $srcFnCol])
        ;

        // Line 4 (0-based): `    positive-int $count = 42;`
        $srcCountCol = (int) strpos($tphpLines[4], '$count');
        $genCountCol = (int) strpos($phpLines[4], '$count = 42');
        expect($map->toGeneratedPosition(4, $srcCountCol))->toBe(['line' => 4, 'column' => $genCountCol])
            ->and($map->toSourcePosition(4, $genCountCol))->toBe(['line' => 4, 'column' => $srcCountCol])
        ;

        // Line 6 (0-based): untouched `    return $x;`
        $srcRetCol = (int) strpos($tphpLines[6], '$x');
        expect($map->toGeneratedPosition(6, $srcRetCol))->toBe(['line' => 6, 'column' => $srcRetCol])
            ->and($map->toSourcePosition(6, $srcRetCol))->toBe(['line' => 6, 'column' => $srcRetCol])
        ;

        // Byte-offset clamping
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

        // Strict mode (default) still throws immediately on the first error
        expect(static fn () => Lang::transpileWithMap($tphp, 'src/Broken.tphp'))
            ->toThrow(TranspileError::class, 'declare(strict_types=0) is not allowed')
        ;

        // Tolerant mode collects all errors and still transpiles valid declarations around them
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

        // SourceMap remains accurate on valid lines after recovered errors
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
            // Point cursor at `\n` right after `Box` still maps after `<T, U>`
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
});
