<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Internal\Cli\CheckCommand;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;

function closureHoistTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('Hoisted Closure @var Signatures in lspMode & `tphp check`', function () {
    test('hoists \Closure<...>(...): ... only in lspMode, expands file-level aliases, leaves plain/runtime closures and user @var untouched', function () {
        $tphp = <<<'TPHP'
<?php

type PosId = positive-int;

$double = static fn (PosId $num): PosId => $num * 2;
$pick = fn<T of int|string>(T $x): T => $x;
$shorthand = <T>(T $x): T => $x;
$nested = fn (positive-int $x): (non-empty-string) => positive-int => fn (string $s): int => $x;
$long = function (non-empty-string $s, int $n = 0): non-empty-string {
    return $s;
};
$retOnly = fn (): list<int> => [1, 2, 3, '4'];
$plain = fn (int $n): int => $n * 2;

/** @var callable(): list<int> */
$manual = fn () => [1, 2, 3, '4'];
TPHP;

        $runtime = Transpiler::transpile($tphp, 'src/Closures.tphp');
        expect($runtime)->not()->toContain('@var \Closure');

        $lsp = Lang::transpileWithMap($tphp, 'src/Closures.tphp', tolerant: true, lspMode: true);
        expect($lsp->hasErrors())->toBeFalse()
            ->and(StreamWrapper::getParser()->parse($lsp->code))->not()->toBeNull()
            ->and($lsp->code)->toContain('@var \Closure(positive-int): positive-int $double')
            ->and($lsp->code)->toContain('@var \Closure<T of int|string>(T): T $pick')
            ->and($lsp->code)->toContain('@var \Closure<T>(T): T $shorthand')
            ->and($lsp->code)->toContain('@var \Closure(positive-int): (\Closure(non-empty-string): positive-int) $nested')
            ->and($lsp->code)->toContain('@var \Closure(non-empty-string, int=): non-empty-string $long')
            ->and($lsp->code)->toContain('@var \Closure(): list<int> $retOnly')
            ->and($lsp->code)->not()->toContain('@var \Closure(int): int $plain')
            ->and($lsp->code)->not()->toContain('$manual */')
            ->and($lsp->syntheticClosureVarOffsets)->toHaveCount(5)
        ;
    });

    test('live `tphp check` with PHPStan catches invalid calls to generic & refined closures without varTag.nativeType noise while preserving user @var errors', function () {
        $repoRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../..'));
        if (! is_file($repoRoot . '/vendor/phpstan/phpstan/phpstan')) {
            $this->markTestSkipped('phpstan not installed in vendor/');
        }

        $tmpDir = closureHoistTempDir('tphp-closure-hoist');
        $shadowDir = closureHoistTempDir('tphp-closure-hoist-shadow');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            if (! @symlink($repoRoot . '/vendor', $tmpDir . '/vendor') && \DIRECTORY_SEPARATOR === '\\') {
                $cmd = 'cmd /d /v:off /s /c "mklink /J "' . str_replace('/', '\\', $tmpDir . '/vendor') . '" "' . str_replace('/', '\\', $repoRoot . '/vendor') . '""';
                $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
                if (\is_resource($proc)) {
                    fclose($pipes[0]);
                    stream_get_contents($pipes[1]);
                    stream_get_contents($pipes[2]);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    proc_close($proc);
                }
            }

            file_put_contents($tmpDir . '/phpstan.neon', "parameters:\n    level: max\n    paths:\n        - src\n");
            file_put_contents($tmpDir . '/src/Closures.tphp', <<<'TPHP'
<?php

namespace ClosureHoistDemo;

$pick = fn<T of int|string>(T $x): T => $x;
$double = static fn (positive-int $n): positive-int => $n * 2;
$shorthand = <T of int>(T $x): T => $x;
$makeAdder = fn (positive-int $base): (positive-int) => positive-int => fn (int $delta): int => $base + $delta;

$okPick = $pick('hello');
$okDouble = $double(21);
$okShort = $shorthand(5);
$okNested = $makeAdder(10)(5);

$badPick = $pick(true);
$badDouble = $double(-5);
$badNested = $makeAdder(10)(-5);
$badReturnClosure = fn (): list<int> => [1, 2, 3, '4'];

/** @var callable(): list<int> */
$userBadVar = fn () => [1, 2, 3, '4'];

var_dump($okPick, $okDouble, $okShort, $okNested, $badPick, $badDouble, $badNested, $badReturnClosure, $userBadVar);
TPHP);

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');

            $exitCode = (new CheckCommand($tmpDir))->execute([
                'check',
                '--tool=phpstan',
                '--format=json',
                '--shadow-dir=' . $shadowDir,
                '--no-progress',
                '--fresh',
            ], $out, $err);

            rewind($out);
            $payload = json_decode((string) stream_get_contents($out), true);
            fclose($out);
            fclose($err);

            expect($exitCode)->toBe(1);
            /** @var list<array{file: string, line: int, column: int, severity: 'error'|'warning', code: string, source: string, message: string}> $diags */
            $diags = $payload['diagnostics'];

            $byLine = [];
            foreach ($diags as $d) {
                $byLine[$d['line']][] = $d['code'];
            }

            expect(isset($byLine[5]))->toBeFalse()
                ->and(isset($byLine[6]))->toBeFalse()
                ->and(isset($byLine[7]))->toBeFalse()
                ->and(isset($byLine[8]))->toBeFalse()
                ->and($byLine[15] ?? [])->toContain('argument.type')
                ->and($byLine[16] ?? [])->toContain('argument.type')
                ->and($byLine[17] ?? [])->toContain('argument.type')
                ->and($byLine[18] ?? [])->toContain('varTag.nativeType')
                ->and($byLine[21] ?? [])->toContain('varTag.nativeType')
            ;
        } finally {
            $vendorLink = $tmpDir . '/vendor';
            if (\DIRECTORY_SEPARATOR === '\\' && is_dir($vendorLink)) {
                @rmdir($vendorLink);
            } elseif (is_link($vendorLink)) {
                @unlink($vendorLink);
            }
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });
});
