<?php

declare(strict_types=1);

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\BuildProgressRenderer;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Cli\TerminalProgress;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function buildProgressTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function buildProgressRemoveDir(string $dir): void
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

describe('TDD: Build Progress Indicator & --no-progress', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('1. BuildProgressRenderer draws compile, copy, autoload, audit, and hooks frames and clears cleanly on done', function () {
        $stream = fopen('php://memory', 'r+');
        expect($stream)->not()->toBeFalse();
        /** @var resource $stream */

        $renderer = new BuildProgressRenderer($stream);
        $renderer->handle(['phase' => 'compile', 'done' => 1, 'total' => 2]);
        $renderer->handle(['phase' => 'compile', 'done' => 2, 'total' => 2]);
        $renderer->handle(['phase' => 'copy', 'done' => 1, 'total' => 1]);
        $renderer->handle(['phase' => 'autoload']);
        $renderer->handle(['phase' => 'audit']);
        $renderer->handle(['phase' => 'hooks', 'elapsed' => 1.2]);
        $renderer->handle(['phase' => 'done']);

        rewind($stream);
        $raw = (string) stream_get_contents($stream);
        fclose($stream);

        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $raw) ?? $raw;

        expect($plain)->toContain('Building')
            ->and($plain)->toContain('50%')
            ->and($plain)->toContain('100%')
            ->and($plain)->toContain('(2/2 files)')
            ->and($plain)->toContain('Copying')
            ->and($plain)->toContain('Autoload')
            ->and($plain)->toContain('Auditing')
            ->and($plain)->toContain('Hooks')
            ->and($plain)->toContain('1.2s')
            ->and($raw)->toEndWith("\r\033[2K")
        ;
    });

    test('2. BuildProgressRenderer suppresses output during initialDelaySec and throttles non-boundary frames', function () {
        $delayedStream = fopen('php://memory', 'r+');
        /** @var resource $delayedStream */

        $delayed = new BuildProgressRenderer($delayedStream, initialDelaySec: 5.0);
        $delayed->handle(['phase' => 'compile', 'done' => 1, 'total' => 10]);
        $delayed->handle(['phase' => 'done']);

        rewind($delayedStream);
        expect((string) stream_get_contents($delayedStream))->toBe('');
        fclose($delayedStream);

        $throttledStream = fopen('php://memory', 'r+');
        /** @var resource $throttledStream */

        $throttled = new BuildProgressRenderer($throttledStream);
        $throttled->handle(['phase' => 'compile', 'done' => 1, 'total' => 10]);
        $throttled->handle(['phase' => 'compile', 'done' => 2, 'total' => 10]);
        $throttled->handle(['phase' => 'compile', 'done' => 3, 'total' => 10]);
        $throttled->handle(['phase' => 'compile', 'done' => 10, 'total' => 10]);

        rewind($throttledStream);
        $raw = (string) stream_get_contents($throttledStream);
        fclose($throttledStream);

        expect($raw)->toContain('(1/10 files)')
            ->and($raw)->not()->toContain('(2/10 files)')
            ->and($raw)->not()->toContain('(3/10 files)')
            ->and($raw)->toContain('(10/10 files)')
        ;
    });

    test('3. Builder::build() emits expected progress phases, skips disabled phases, and always emits done on TranspileError', function () {
        $tmpDir = buildProgressTempDir('tphp-build-progress');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Alpha.tphp', "<?php\n\nnamespace Prog;\n\nclass Alpha<T> {}\n");
            file_put_contents($tmpDir . '/src/Beta.tphp', "<?php\n\nnamespace Prog;\n\nclass Beta {}\n");
            file_put_contents($tmpDir . '/src/Plain.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Prog;\n\nclass Plain {}\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'copy_php' => true,
                'emit_autoload' => true,
                'hooks' => [
                    'after_build' => [
                        static function (): void {
                        },
                    ],
                ],
            ]);

            /** @var list<array<string, mixed>> $fullEvents */
            $fullEvents = [];
            Builder::build(onProgress: static function (array $event) use (&$fullEvents): void {
                $fullEvents[] = $event;
            });

            $fullPhases = array_column($fullEvents, 'phase');
            expect($fullPhases)->toBe(['compile', 'compile', 'copy', 'autoload', 'audit', 'hooks', 'done'])
                ->and($fullEvents[0]['done'])->toBe(1)
                ->and($fullEvents[0]['total'])->toBe(2)
                ->and($fullEvents[1]['done'])->toBe(2)
                ->and($fullEvents[1]['total'])->toBe(2)
                ->and($fullEvents[2]['done'])->toBe(1)
                ->and($fullEvents[2]['total'])->toBe(1)
            ;

            /** @var list<string> $minimalPhases */
            $minimalPhases = [];
            Builder::build(
                force: true,
                copyPhpOverride: false,
                emitAutoloadOverride: false,
                runHooks: false,
                onProgress: static function (array $event) use (&$minimalPhases): void {
                    $minimalPhases[] = $event['phase'];
                },
            );

            expect($minimalPhases)->toBe(['compile', 'compile', 'audit', 'done']);

            file_put_contents($tmpDir . '/src/Broken.tphp', "<?php\n\nenum Bad<T> { case A; }\n");
            /** @var list<string> $errorPhases */
            $errorPhases = [];

            expect(static function () use (&$errorPhases): void {
                Builder::build(
                    force: true,
                    onProgress: static function (array $event) use (&$errorPhases): void {
                        $errorPhases[] = $event['phase'];
                    },
                );
            })->toThrow(TranspileError::class);

            expect(end($errorPhases))->toBe('done');
        } finally {
            buildProgressRemoveDir($tmpDir);
        }
    });

    test('4. BuildCommand supports --no-progress, TerminalProgress respects CI/TERM/non-TTY, and help lists --no-progress', function () {
        $tmpDir = buildProgressTempDir('tphp-build-progress-cli');
        $prevCi = getenv('CI');
        $prevTerm = getenv('TERM');

        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        $helpOut = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */
        /** @var resource $helpOut */

        try {
            expect(TerminalProgress::isSupported($err))->toBeFalse();

            putenv('CI=1');
            expect(TerminalProgress::isSupported(\STDERR))->toBeFalse();

            putenv('CI=0');
            putenv('TERM=dumb');
            expect(TerminalProgress::isSupported(\STDERR))->toBeFalse();

            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\n\nclass Box<T> {}\n");
            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**'], 'out_dir' => 'dist']);

            expect(CommandRunner::run(['build', '--no-progress'], $out, $err))->toBe(0);
            rewind($err);
            expect((string) stream_get_contents($err))->toBe('');

            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('--no-progress');
        } finally {
            if ($prevCi === false) {
                putenv('CI');
            } else {
                putenv('CI=' . $prevCi);
            }
            if ($prevTerm === false) {
                putenv('TERM');
            } else {
                putenv('TERM=' . $prevTerm);
            }
            fclose($out);
            fclose($err);
            fclose($helpOut);
            buildProgressRemoveDir($tmpDir);
        }
    });
});
