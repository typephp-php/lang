<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\BuildProgressRenderer;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Check\CheckOutputFormatter;
use TypePHP\Lang\Internal\Cli\BuildCommand;
use TypePHP\Lang\Internal\Cli\DurationFormatter;
use TypePHP\Lang\Internal\Cli\FmtCommand;
use TypePHP\Lang\Internal\Formatter\FmtProgressRenderer;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function durationTestTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function durationTestRemoveDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $item) {
        if (! ($item instanceof SplFileInfo)) {
            continue;
        }
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

describe('TDD: Duration Counters for `tphp build` and `tphp fmt`', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('1. DurationFormatter formats ms/s identically to CheckOutputFormatter and clamps negative values', function () {
        expect(DurationFormatter::format(-5))->toBe('0ms')
            ->and(DurationFormatter::format(0))->toBe('0ms')
            ->and(DurationFormatter::format(250))->toBe('250ms')
            ->and(DurationFormatter::format(999))->toBe('999ms')
            ->and(DurationFormatter::format(1000))->toBe('1.00s')
            ->and(DurationFormatter::format(1420))->toBe('1.42s')
            ->and(DurationFormatter::elapsedMs(hrtime(true)))->toBeGreaterThanOrEqual(0)
        ;

        $checkText = CheckOutputFormatter::format('text', 'phpstan', [], true, durationMs: 1420);
        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $checkText) ?? $checkText;
        expect($plain)->toContain('phpstan · 1.42s')
            ->and($plain)->toContain('(phpstan · 1.42s)')
        ;
    });

    test('2. Builder::build() reports duration_ms and BuildCommand displays duration in header and summary line', function () {
        $tmpDir = durationTestTempDir('tphp-build-duration');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\n\nnamespace DurDemo;\n\nclass Box<T> {}\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**'], 'out_dir' => 'dist']);

            $res = Builder::build();
            expect($res['duration_ms'])->toBeInt()
                ->and($res['duration_ms'])->toBeGreaterThanOrEqual(0)
            ;

            $exitCode = (new BuildCommand())->execute(['build', '--no-progress'], $out, $err);
            rewind($out);
            $plain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($out)) ?? '';

            expect($exitCode)->toBe(0)
                ->and($plain)->toMatch('/AOT Build\s+\d+(?:ms|\.\d{2}s)/')
                ->and($plain)->toMatch('/Build complete\s+\(\d+(?:ms|\.\d{2}s)\)/')
            ;
        } finally {
            fclose($out);
            fclose($err);
            durationTestRemoveDir($tmpDir);
        }
    });

    test('3. FmtCommand displays duration in header and status line across format, --check dirty, and --check clean modes', function () {
        $tmpDir = durationTestTempDir('tphp-fmt-duration');
        $out1 = fopen('php://memory', 'r+');
        $out2 = fopen('php://memory', 'r+');
        $out3 = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out1 */
        /** @var resource $out2 */
        /** @var resource $out3 */
        /** @var resource $err */

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Dirty.tphp', "<?php\n\$x=1;\n");

            $cmd = new FmtCommand();

            expect($cmd->execute(['fmt', '--check', '--no-progress', $tmpDir . '/src'], $out1, $err))->toBe(1);
            rewind($out1);
            $dirtyCheckPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($out1)) ?? '';

            expect($dirtyCheckPlain)->toMatch('/Format\s+\d+(?:ms|\.\d{2}s)/')
                ->and($dirtyCheckPlain)->toMatch('/file\(s\) need formatting\s+\(\d+(?:ms|\.\d{2}s)\):/')
            ;

            expect($cmd->execute(['fmt', '--no-progress', $tmpDir . '/src'], $out2, $err))->toBe(0);
            rewind($out2);
            $fmtPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($out2)) ?? '';

            expect($fmtPlain)->toMatch('/Format\s+\d+(?:ms|\.\d{2}s)/')
                ->and($fmtPlain)->toMatch('/Format complete\s+\(\d+(?:ms|\.\d{2}s)\)/')
            ;

            expect($cmd->execute(['fmt', '--check', '--no-progress', $tmpDir . '/src'], $out3, $err))->toBe(0);
            rewind($out3);
            $cleanCheckPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($out3)) ?? '';

            expect($cleanCheckPlain)->toMatch('/Format\s+\d+(?:ms|\.\d{2}s)/')
                ->and($cleanCheckPlain)->toMatch('/already formatted\.\s+\(\d+(?:ms|\.\d{2}s)\)/')
            ;
        } finally {
            fclose($out1);
            fclose($out2);
            fclose($out3);
            fclose($err);
            durationTestRemoveDir($tmpDir);
        }
    });

    test('4. BuildProgressRenderer and FmtProgressRenderer show live elapsed seconds when elapsed >= 0.1s', function () {
        $buildStream = fopen('php://memory', 'r+');
        /** @var resource $buildStream */
        $buildRenderer = new BuildProgressRenderer($buildStream);
        $buildRenderer->handle(['phase' => 'compile', 'done' => 1, 'total' => 2, 'elapsed' => 1.5]);
        $buildRenderer->handle(['phase' => 'copy', 'done' => 1, 'total' => 1, 'elapsed' => 0.4]);
        rewind($buildStream);
        $buildPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($buildStream)) ?? '';
        fclose($buildStream);

        expect($buildPlain)->toContain('1.5s')
            ->and($buildPlain)->toContain('0.4s')
        ;

        $fmtStream = fopen('php://memory', 'r+');
        /** @var resource $fmtStream */
        $fmtRenderer = new FmtProgressRenderer($fmtStream);
        $fmtRenderer->handle(['phase' => 'format', 'done' => 1, 'total' => 2, 'elapsed' => 2.3]);
        $fmtRenderer->handle(['phase' => 'check', 'done' => 1, 'total' => 1, 'elapsed' => 0.2]);
        rewind($fmtStream);
        $fmtPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($fmtStream)) ?? '';
        fclose($fmtStream);

        expect($fmtPlain)->toContain('2.3s')
            ->and($fmtPlain)->toContain('0.2s')
        ;
    });
});
