<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Cli\FmtCommand;
use TypePHP\Lang\Internal\Formatter\FmtProgressRenderer;

function fmtProgressTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function fmtProgressRemoveDir(string $dir): void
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

describe('TDD: Format Progress Indicator & --no-progress', function () {
    test('1. FmtProgressRenderer draws format and check progress frames and clears cleanly on done', function () {
        $stream = fopen('php://memory', 'r+');
        expect($stream)->not()->toBeFalse();
        /** @var resource $stream */

        $renderer = new FmtProgressRenderer($stream);
        $renderer->handle(['phase' => 'format', 'done' => 1, 'total' => 2]);
        $renderer->handle(['phase' => 'format', 'done' => 2, 'total' => 2]);
        $renderer->handle(['phase' => 'check', 'done' => 1, 'total' => 1]);
        $renderer->handle(['phase' => 'done']);

        rewind($stream);
        $raw = (string) stream_get_contents($stream);
        fclose($stream);

        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $raw) ?? $raw;

        expect($plain)->toContain('Formatting')
            ->and($plain)->toContain('50%')
            ->and($plain)->toContain('100%')
            ->and($plain)->toContain('(2/2 files)')
            ->and($plain)->toContain('Checking')
            ->and($plain)->toContain('(1/1 files)')
            ->and($raw)->toEndWith("\r\033[2K")
        ;
    });

    test('2. FmtProgressRenderer suppresses output during initialDelaySec and throttles non-boundary frames', function () {
        $delayedStream = fopen('php://memory', 'r+');
        /** @var resource $delayedStream */

        $delayed = new FmtProgressRenderer($delayedStream, initialDelaySec: 5.0);
        $delayed->handle(['phase' => 'format', 'done' => 1, 'total' => 10]);
        $delayed->handle(['phase' => 'done']);

        rewind($delayedStream);
        expect((string) stream_get_contents($delayedStream))->toBe('');
        fclose($delayedStream);

        $throttledStream = fopen('php://memory', 'r+');
        /** @var resource $throttledStream */

        $throttled = new FmtProgressRenderer($throttledStream);
        $throttled->handle(['phase' => 'format', 'done' => 1, 'total' => 10]);
        $throttled->handle(['phase' => 'format', 'done' => 2, 'total' => 10]);
        $throttled->handle(['phase' => 'format', 'done' => 3, 'total' => 10]);
        $throttled->handle(['phase' => 'format', 'done' => 10, 'total' => 10]);

        rewind($throttledStream);
        $raw = (string) stream_get_contents($throttledStream);
        fclose($throttledStream);

        expect($raw)->toContain('(1/10 files)')
            ->and($raw)->not()->toContain('(2/10 files)')
            ->and($raw)->not()->toContain('(3/10 files)')
            ->and($raw)->toContain('(10/10 files)')
        ;
    });

    test('3. FmtCommand emits format/check/done progress events, honors --no-progress, stays silent on non-TTY, and lists --no-progress in help', function () {
        $tmpDir = fmtProgressTempDir('tphp-fmt-progress');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        $helpOut = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */
        /** @var resource $helpOut */

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $a = $tmpDir . '/src/Alpha.tphp';
            $b = $tmpDir . '/src/Beta.tphp';
            file_put_contents($a, "<?php\n\$a=1;\n");
            file_put_contents($b, "<?php\n\n\$b = 2;\n");

            $cmd = new FmtCommand();

            /** @var list<array{phase: string, done?: int, total?: int}> $checkEvents */
            $checkEvents = [];
            $checkCode = $cmd->execute(
                ['fmt', '--check', $tmpDir . '/src'],
                $out,
                $err,
                static function (array $event) use (&$checkEvents): void {
                    $checkEvents[] = $event;
                },
            );

            expect($checkCode)->toBe(1)
                ->and(array_column($checkEvents, 'phase'))->toBe(['check', 'check', 'done'])
                ->and($checkEvents[0]['done'])->toBe(1)
                ->and($checkEvents[0]['total'])->toBe(2)
                ->and($checkEvents[1]['done'])->toBe(2)
                ->and($checkEvents[1]['total'])->toBe(2)
            ;

            /** @var list<array{phase: string, done?: int, total?: int}> $formatEvents */
            $formatEvents = [];
            $fmtCode = $cmd->execute(
                ['fmt', $tmpDir . '/src'],
                $out,
                $err,
                static function (array $event) use (&$formatEvents): void {
                    $formatEvents[] = $event;
                },
            );

            expect($fmtCode)->toBe(0)
                ->and(array_column($formatEvents, 'phase'))->toBe(['format', 'format', 'done'])
            ;

            /** @var list<array{phase: string, done?: int, total?: int}> $disabledEvents */
            $disabledEvents = [];
            $noProgCode = $cmd->execute(
                ['fmt', '--no-progress', $tmpDir . '/src'],
                $out,
                $err,
                static function (array $event) use (&$disabledEvents): void {
                    $disabledEvents[] = $event;
                },
            );

            rewind($err);
            expect($noProgCode)->toBe(0)
                ->and($disabledEvents)->toBe([])
                ->and((string) stream_get_contents($err))->toBe('')
            ;

            $emptyDir = $tmpDir . '/empty';
            mkdir($emptyDir, 0777, true);
            /** @var list<array{phase: string, done?: int, total?: int}> $emptyEvents */
            $emptyEvents = [];
            $emptyCode = $cmd->execute(
                ['fmt', $emptyDir],
                $out,
                $err,
                static function (array $event) use (&$emptyEvents): void {
                    $emptyEvents[] = $event;
                },
            );

            expect($emptyCode)->toBe(0)
                ->and($emptyEvents)->toBe([])
            ;

            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('fmt');
            rewind($helpOut);
            $helpLines = explode("\n", (string) stream_get_contents($helpOut));
            $fmtHelp = array_values(array_filter($helpLines, static fn (string $line): bool => str_contains($line, 'Format .tphp files')));
            expect($fmtHelp)->toHaveCount(1)
                ->and($fmtHelp[0])->toContain('--no-progress')
            ;
        } finally {
            fclose($out);
            fclose($err);
            fclose($helpOut);
            fmtProgressRemoveDir($tmpDir);
        }
    });
});
