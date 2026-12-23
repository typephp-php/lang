<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Formatter\Formatter;
use TypePHP\Lang\Internal\Lsp\DiagnosticFilter;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\Lang\SourceMap;

function discoveredEdgeTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('TDD: Discovered Edge Cases (#1, #2, #4, #5, #6)', function () {
    test('#1: ShadowWorkspace skips project-root storage/, var/, cache/, and .tphp-check while syncing nested src/Storage/ and src/cache/', function () {
        $projectDir = discoveredEdgeTempDir('tphp-edge1-proj');
        $shadowDir = discoveredEdgeTempDir('tphp-edge1-shadow');

        try {
            mkdir($projectDir . '/src/Storage', 0777, true);
            mkdir($projectDir . '/src/cache', 0777, true);
            mkdir($projectDir . '/storage/framework/views', 0777, true);
            mkdir($projectDir . '/var/cache', 0777, true);
            mkdir($projectDir . '/cache', 0777, true);
            mkdir($projectDir . '/.tphp-check', 0777, true);

            file_put_contents($projectDir . '/src/Storage/Driver.tphp', "<?php\n\nnamespace App\\Storage;\n\nclass Driver<T> {}\n");
            file_put_contents($projectDir . '/src/cache/Store.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Cache;\n\nclass Store {}\n");
            file_put_contents($projectDir . '/storage/framework/views/compiled.php', "<?php\necho 'cached view';\n");
            file_put_contents($projectDir . '/storage/temp.tphp', "<?php\nclass TempStorage {}\n");
            file_put_contents($projectDir . '/var/cache/AppKernel.php', "<?php\nclass CachedKernel {}\n");
            file_put_contents($projectDir . '/cache/routes.php', "<?php\nreturn [];\n");
            file_put_contents($projectDir . '/.tphp-check/stale.php', "<?php\nclass StaleCheck {}\n");

            $workspace = new ShadowWorkspace($projectDir, $shadowDir);
            $workspace->syncAll();

            expect(is_file($shadowDir . '/src/Storage/Driver.php'))->toBeTrue()
                ->and(is_file($shadowDir . '/src/cache/Store.php'))->toBeTrue()
                ->and(is_file($shadowDir . '/storage/framework/views/compiled.php'))->toBeFalse()
                ->and(is_file($shadowDir . '/storage/temp.php'))->toBeFalse()
                ->and(is_file($shadowDir . '/var/cache/AppKernel.php'))->toBeFalse()
                ->and(is_file($shadowDir . '/cache/routes.php'))->toBeFalse()
                ->and(is_file($shadowDir . '/.tphp-check/stale.php'))->toBeFalse()
            ;

            $watchedStorage = $projectDir . '/storage/framework/views/watched.php';
            $watchedVar = $projectDir . '/var/cache/watched.php';
            $watchedCache = $projectDir . '/cache/watched.php';
            $watchedNested = $projectDir . '/src/cache/WatchedStore.php';

            file_put_contents($watchedStorage, "<?php\necho 'v2';\n");
            file_put_contents($watchedVar, "<?php\nclass WatchedVar {}\n");
            file_put_contents($watchedCache, "<?php\nreturn [];\n");
            file_put_contents($watchedNested, "<?php\n\nnamespace App\\Cache;\n\nclass WatchedStore {}\n");

            $workspace->syncPhpFile($watchedStorage, 1);
            $workspace->syncPhpFile($watchedVar, 1);
            $workspace->syncPhpFile($watchedCache, 1);
            $workspace->syncPhpFile($watchedNested, 1);

            expect(is_file($shadowDir . '/src/cache/WatchedStore.php'))->toBeTrue()
                ->and(is_file($shadowDir . '/storage/framework/views/watched.php'))->toBeFalse()
                ->and(is_file($shadowDir . '/var/cache/watched.php'))->toBeFalse()
                ->and(is_file($shadowDir . '/cache/watched.php'))->toBeFalse()
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('#2: ClosureCaptureScanner avoids spurious captures on for-loop initializers, chained assignments, and block-local writes while preserving genuine outer reads', function () {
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
            // Expected to FAIL (RED) before fix:
            ->and($php)->toContain('$basicFor = function () use ($limit): int {')
            ->and($php)->toContain('$multiInitFor = function () use ($start, $limit): int {')
            ->and($php)->toContain('$nestedForNotLeaked = function () use ($flag, $limit, $acc): int {')
            ->and($php)->toContain('$bracelessNestedFor = function () use ($flag, $limit, $acc): int {')
            ->and($php)->toContain('$nestedForReadAfter = function () use ($flag, $limit, $acc, $i): int {')
            ->and($php)->toContain('$chainedAssign = function (): int {')
            ->and($php)->toContain('$blockLocal = function () use ($flag, $start): int {')
            // Guards that MUST stay captured:
            ->and($php)->toContain('$readsOuterInInit = function () use ($i, $limit): int {')
            ->and($php)->toContain('$emptyInitFor = function () use ($i, $limit): int {')
            ->and($php)->toContain('$condOverwriteReadAfter = function () use ($flag, $tmp): int {')
            ->and($php)->toContain('$switchCaseRead = function (int $n) use ($tmp): int {')
        ;
    });

    test('#4a: SourceMap preserves exact offset semantics across stacked insertions, adjacent deletions, isRangeEnd, and out-of-order relocations', function () {
        // Stacked zero-width insertions at src=10 followed by a replacement [10, 15) -> [25, 28),
        // then a deletion [20, 25) -> [33, 33) immediately followed by an insertion at src=25 -> [33, 40)
        $source = str_repeat('a', 40);
        $generated = str_repeat('b', 55);
        $segments = [
            ['srcStart' => 10, 'srcEnd' => 10, 'genStart' => 10, 'genEnd' => 16],
            ['srcStart' => 10, 'srcEnd' => 10, 'genStart' => 16, 'genEnd' => 25],
            ['srcStart' => 10, 'srcEnd' => 15, 'genStart' => 25, 'genEnd' => 28],
            ['srcStart' => 20, 'srcEnd' => 25, 'genStart' => 33, 'genEnd' => 33],
            ['srcStart' => 25, 'srcEnd' => 25, 'genStart' => 33, 'genEnd' => 40],
        ];
        // Out-of-order source offsets (like hoisted class-body type aliases) sorted by genStart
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
            ->and($map->toGeneratedOffset(22))->toBe(35) // relocated
            ->and($map->toGeneratedOffset(24))->toBe(37) // relocation end inside deleted segment
            ->and($map->toGeneratedOffset(25))->toBe(40)
            ->and($map->toGeneratedOffset(31))->toBe(12) // hoisted relocation
            ->and($map->toSourceOffset(9))->toBe(9)
            ->and($map->toSourceOffset(12))->toBe(31) // hoisted relocation
            ->and($map->toSourceOffset(15, isRangeEnd: true))->toBe(35)
            ->and($map->toSourceOffset(20))->toBe(10) // inside synthetic insertion
            ->and($map->toSourceOffset(25))->toBe(10)
            ->and($map->toSourceOffset(28, isRangeEnd: true))->toBe(15)
            ->and($map->toSourceOffset(33, isRangeEnd: true))->toBe(20) // before deletion
            ->and($map->toSourceOffset(33, isRangeEnd: false))->toBe(25) // after deletion / start of insertion
            ->and($map->toSourceOffset(35))->toBe(22) // relocated inside insertion
            ->and($map->toSourceOffset(40))->toBe(25)
            ->and($map->toSourceOffset(45))->toBe(30)
            ->and($map->isSyntheticInsertion(17, 22))->toBeTrue()
            ->and($map->isSyntheticInsertion(11, 15))->toBeFalse() // backed by relocation
            ->and($map->isSyntheticInsertion(25, 28))->toBeFalse() // non-empty replacement
            ->and($map->findRelocationContaining(34, 37))->toBe($relocations[1])
        ;
    });

    test('#4b: SourceMap scales logarithmically on large files with thousands of segments', function () {
        $segmentCount = 5000;
        $segments = [];
        $srcCursor = 0;
        $genCursor = 0;

        for ($i = 0; $i < $segmentCount; $i++) {
            $srcStart = $srcCursor + 10;
            $srcEnd = $srcStart + 12; // e.g. positive-int (12 bytes)
            $genStart = $genCursor + 10;
            $genEnd = $genStart + 3;  // e.g. int (3 bytes)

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

        // O(N) linear scan does ~16M iterations here; O(log N) binary search completes in < 20ms
        expect($elapsedSeconds)->toBeLessThan(0.15);
    });

    test('#5: DiagnosticFilter computes UTF-16 code-unit end columns when TranspileError falls back to sourceLine', function () {
        $lfSource = "<?php\n\n    /* café 🚀 */ function bad(positive-innt \$x): void {}\n";
        $crlfSource = str_replace("\n", "\r\n", $lfSource);

        $lfRes = Lang::transpileWithMap($lfSource, 'src/Utf16Err.tphp', tolerant: true);
        $crlfRes = Lang::transpileWithMap($crlfSource, 'src/Utf16Err.tphp', tolerant: true);

        expect($lfRes->diagnostics)->toHaveCount(1)
            ->and($lfRes->diagnostics[0]->startOffset)->toBe(-1)
        ;

        $lfDiags = DiagnosticFilter::fromTranspileErrors($lfRes->diagnostics, $lfSource);
        $crlfDiags = DiagnosticFilter::fromTranspileErrors($crlfRes->diagnostics, $crlfSource);

        // Line 2 is: "    /* café 🚀 */ function bad(positive-innt $x): void {}"
        // UTF-8 byte length is 60, UTF-16 code-unit length is 57 ('é' = 1 unit, '🚀' = 2 units).
        // Expected to FAIL (RED) before fix: currently returns 60.
        expect($lfDiags[0]['range'])->toBe([
            'start' => ['line' => 2, 'character' => 4],
            'end' => ['line' => 2, 'character' => 57],
        ])->and($crlfDiags[0]['range'])->toBe([
            'start' => ['line' => 2, 'character' => 4],
            'end' => ['line' => 2, 'character' => 57],
        ]);
    });

    test('#6: Formatter fails safe and returns input unchanged (and [] LSP edits) on plain PHP syntax errors', function () {
        $invalidCases = [
            "<?php\nfunction bad(int \$a int \$b):int{return \$a;}\n",
            "<?php\n\$x=1+;\n",
            "<?php\n\$a=1\n\$b=2;\n",
            "<?php\nclass Broken{public function f():int{return}}\n",
        ];

        foreach ($invalidCases as $broken) {
            expect(Formatter::format($broken, 'src/BrokenPhp.tphp'))->toBe($broken)
                ->and(Formatter::formatToEdits($broken, 'src/BrokenPhp.tphp'))->toBe([])
            ;
        }

        $valid = "<?php\nclass Box<T>{\npublic non-empty-string \$name{get=>trim(\$this->name);}\npublic function run():array{id:positive-int}{\$f=fn(int \$x):int{return \$x+1;};return ['id'=>\$f(1)];}\n}\n";
        $formatted = Formatter::format($valid, 'src/ValidGuard.tphp');

        expect($formatted)->not()->toBe($valid)
            ->and($formatted)->toContain('class Box<T>')
            ->and($formatted)->toContain('array{id: positive-int}')
            ->and(Formatter::format($formatted, 'src/ValidGuard.tphp'))->toBe($formatted)
        ;
    });
});
