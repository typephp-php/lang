<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Check\AnalyzerAdapter;
use TypePHP\Lang\Internal\Check\CheckOutputFormatter;
use TypePHP\Lang\Internal\Check\CheckProgressRenderer;
use TypePHP\Lang\Internal\Check\PhpStanAdapter;
use TypePHP\Lang\Internal\Check\ShadowChecker;
use TypePHP\Lang\Internal\Cli\CheckCommand;
use TypePHP\Lang\Internal\Cli\CommandRunner;

function checkTestCreateDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function checkTestRemoveDir(string $dir): void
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
        $path = $item->getPathname();
        $useRmdir = \DIRECTORY_SEPARATOR === '\\'
            ? ($item->isDir() || ($item->isLink() && ! is_file($path)))
            : (! $item->isLink() && $item->isDir());

        if ($useRmdir) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}

describe('`tphp check` (Tool-Agnostic Static Analysis Engine & PHPStan Adapter)', function () {
    test('PhpStanAdapter parses file errors, global errors, clean output, and non-JSON failures accurately', function () {
        $adapter = new PhpStanAdapter();

        expect($adapter->parseOutput('', '', 0))->toBe([
            'ok' => true,
            'diagnostics' => [],
            'error' => null,
        ]);

        $json = (string) json_encode([
            'totals' => ['errors' => 1, 'file_errors' => 1],
            'files' => [
                '/tmp/shadow/src/Box.php' => [
                    'errors' => 1,
                    'messages' => [
                        [
                            'message' => 'Parameter #1 $box expects Box<string>, Box<int> given.',
                            'line' => 14,
                            'ignorable' => true,
                            'identifier' => 'argument.type',
                        ],
                    ],
                ],
            ],
            'errors' => ['Configuration warning or crash'],
        ]);

        $parsed = $adapter->parseOutput("PHP Notice: noisy prefix\n" . $json, '', 1);
        expect($parsed['ok'])->toBeTrue()
            ->and($parsed['diagnostics'])->toHaveCount(2)
            ->and($parsed['diagnostics'][0])->toBe([
                'file' => '/tmp/shadow/src/Box.php',
                'line' => 14,
                'column' => 0,
                'severity' => 'error',
                'code' => 'argument.type',
                'source' => 'phpstan',
                'message' => 'Parameter #1 $box expects Box<string>, Box<int> given.',
            ])
            ->and($parsed['diagnostics'][1]['code'])->toBe('phpstan_error')
            ->and($parsed['diagnostics'][1]['message'])->toBe('Configuration warning or crash')
        ;

        $bad = $adapter->parseOutput('not json', 'Fatal crash', 255);
        expect($bad['ok'])->toBeFalse()
            ->and($bad['error'])->toBe('Fatal crash')
        ;
    });

    test('CheckOutputFormatter emits grouped text, JSON, and properly escaped GitHub Actions annotations', function () {
        $diags = [
            [
                'file' => 'src/Box.tphp',
                'line' => 20,
                'column' => 0,
                'severity' => 'error',
                'code' => 'return.type',
                'source' => 'phpstan',
                'message' => 'Wrong return',
            ],
            [
                'file' => 'src/Box.tphp',
                'line' => 10,
                'column' => 5,
                'severity' => 'error',
                'code' => 'argument.type',
                'source' => 'phpstan',
                'message' => "Line 1\n100% wrong",
            ],
            [
                'file' => 'src/Alpha.tphp',
                'line' => 3,
                'column' => 0,
                'severity' => 'warning',
                'code' => 'unused',
                'source' => 'tphp',
                'message' => 'Unused symbol',
            ],
        ];

        $text = CheckOutputFormatter::format('text', 'phpstan', $diags, true, targets: ['src/'], durationMs: 1420);
        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $text) ?? $text;

        expect($plain)->toContain('Check')
            ->and($plain)->toContain('phpstan · src/ · 1.42s')
            ->and($plain)->not()->toContain('2 files ·')
            ->and($plain)->toContain('╭─')
            ->and($plain)->toContain('╰─')
            ->and($plain)->toContain('src/Alpha.tphp · 1 warning')
            ->and($plain)->toContain('src/Alpha.tphp:3')
            ->and($plain)->toContain('src/Box.tphp · 2 errors')
            ->and($plain)->toContain('src/Box.tphp:10:5')
            ->and($plain)->toContain('src/Box.tphp:20')
            ->and($plain)->toContain('[argument.type]')
            ->and($plain)->toContain('[return.type]')
            ->and($plain)->toContain('FAIL')
            ->and($plain)->toContain('2 errors, 1 warning in 2 files')
            ->and((int) strpos($plain, 'src/Alpha.tphp'))->toBeLessThan((int) strpos($plain, 'src/Box.tphp'))
            ->and((int) strpos($plain, 'src/Box.tphp:10:5'))->toBeLessThan((int) strpos($plain, 'src/Box.tphp:20'))
        ;

        $cleanText = CheckOutputFormatter::format('text', 'phpstan', [], true, durationMs: 250);
        $cleanPlain = preg_replace('/\x1b\[[0-9;]*m/', '', $cleanText) ?? $cleanText;
        expect($cleanPlain)->toContain('PASS')
            ->and($cleanPlain)->toContain('No errors found.')
            ->and($cleanPlain)->toContain('(phpstan · 250ms)')
        ;

        $json = json_decode(CheckOutputFormatter::format('json', 'phpstan', $diags, true), true);
        expect($json['tool'])->toBe('phpstan')
            ->and($json['ok'])->toBeFalse()
            ->and($json['diagnostics'])->toBe($diags)
        ;

        $github = CheckOutputFormatter::format('github', 'phpstan', [$diags[1]], true);
        expect($github)->toBe("::error file=src/Box.tphp,line=10,col=5,title=argument.type::Line 1%0A100%25 wrong\n");
    });

    test('ShadowChecker stays analyzer-agnostic with custom adapters, mirrors configs, isolates TranspileErrors, and validates CLI flags', function () {
        $tmpDir = checkTestCreateDir('tphp-check-custom');
        $shadowDir = checkTestCreateDir('tphp-check-custom-shadow');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/phpstan.neon', "parameters:\n    level: max\n");
            file_put_contents($tmpDir . '/src/Sample.tphp', "<?php\n\nfunction ok(positive-int \$n): int { return \$n; }\n");

            $capturedCmd = [];
            $fakeAdapter = new class ($capturedCmd) implements AnalyzerAdapter {
                /**
                 * @param list<string> $capturedCmd
                 */
                public function __construct(private array &$capturedCmd)
                {
                }

                public function name(): string
                {
                    return 'fake';
                }

                public function installHint(): string
                {
                    return 'install fake';
                }

                public function hasConfig(string $projectRoot): bool
                {
                    return true;
                }

                public function detectBinary(string $projectRoot): ?string
                {
                    return \PHP_BINARY;
                }

                public function buildCommand(string $binary, array $paths, array $extraArgs): array
                {
                    $this->capturedCmd = [$binary, ...$extraArgs, ...$paths];

                    return [$binary, '-r', 'echo "[]";'];
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    return ['ok' => true, 'diagnostics' => [], 'error' => null];
                }
            };

            $checker = new ShadowChecker([$fakeAdapter]);
            $res = $checker->check(
                projectRoot: $tmpDir,
                tool: 'auto',
                paths: ['src/Sample.tphp'],
                extraArgs: ['--strict'],
                shadowDirOverride: $shadowDir,
                fresh: true,
            );

            expect($res['ok'])->toBeTrue()
                ->and($res['exitCode'])->toBe(0)
                ->and($res['tool'])->toBe('fake')
                ->and($capturedCmd)->toBe([\PHP_BINARY, '--strict', 'src/Sample.php'])
                ->and(is_file($shadowDir . '/phpstan.neon'))->toBeTrue()
                ->and(is_link($shadowDir . '/phpstan.neon'))->toBeFalse()
                ->and(is_file($shadowDir . '/src/Sample.php'))->toBeTrue()
            ;

            file_put_contents($tmpDir . '/src/Broken.tphp', "<?php\n\nclass Box<T, T> {}\n");
            $brokenRes = $checker->check($tmpDir, 'auto', ['src/Broken.tphp'], [], $shadowDir);
            expect($brokenRes['exitCode'])->toBe(1)
                ->and($brokenRes['diagnostics'])->toHaveCount(1)
                ->and($brokenRes['diagnostics'][0]['file'])->toBe('src/Broken.tphp')
                ->and($brokenRes['diagnostics'][0]['line'])->toBe(3)
                ->and($brokenRes['diagnostics'][0]['code'])->toBe('duplicate_template_parameter')
            ;

            $missingRes = $checker->check($tmpDir, 'auto', ['src/Box.tphp'], [], $shadowDir);
            expect($missingRes['ok'])->toBeFalse()
                ->and($missingRes['exitCode'])->toBe(1)
                ->and($missingRes['error'])->toBe("Target path 'src/Box.tphp' does not exist.")
                ->and((string) $missingRes['error'])->not()->toContain('tphp-check-')
            ;

            $failingAdapter = new class () implements AnalyzerAdapter {
                public function name(): string
                {
                    return 'failing';
                }

                public function installHint(): string
                {
                    return 'install failing';
                }

                public function hasConfig(string $projectRoot): bool
                {
                    return true;
                }

                public function detectBinary(string $projectRoot): ?string
                {
                    return \PHP_BINARY;
                }

                public function buildCommand(string $binary, array $paths, array $extraArgs): array
                {
                    return [$binary, '-r', 'echo getcwd(); exit(1);'];
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    return [
                        'ok' => false,
                        'diagnostics' => [],
                        'error' => 'Failed reading ' . $stdout . '/phpstan.neon',
                    ];
                }
            };

            $scrubbedRes = (new ShadowChecker([$failingAdapter]))->check(
                projectRoot: $tmpDir,
                tool: 'failing',
                paths: [$shadowDir],
                shadowDirOverride: $shadowDir,
            );
            expect($scrubbedRes['ok'])->toBeFalse()
                ->and($scrubbedRes['error'])->toBe('Failed reading phpstan.neon')
                ->and((string) $scrubbedRes['error'])->not()->toContain($shadowDir)
            ;

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            $helpOut = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */
            /** @var resource $helpOut */

            $cmd = new CheckCommand($tmpDir, $checker);
            expect($cmd->execute(['check', '--format=xml'], $out, $err))->toBe(1)
                ->and($cmd->execute(['check', '--tool='], $out, $err))->toBe(1)
                ->and($cmd->execute(['check', '--unknown'], $out, $err))->toBe(1)
            ;

            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('check');

            fclose($out);
            fclose($err);
            fclose($helpOut);
        } finally {
            checkTestRemoveDir($tmpDir);
            checkTestRemoveDir($shadowDir);
        }
    });

    test('runs real PHPStan live via `tphp check --tool=phpstan` and reports exact .tphp lines across multi-tag PHPDocs and plain .php', function () {
        $repoRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../..'));
        $phpstanBin = $repoRoot . '/vendor/phpstan/phpstan/phpstan';
        if (! is_file($phpstanBin)) {
            $this->markTestSkipped('phpstan not installed in vendor/');
        }

        $tmpDir = checkTestCreateDir('tphp-check-live');
        $shadowDir = checkTestCreateDir('tphp-check-live-shadow');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/phpstan.neon', <<<'NEON'
parameters:
    level: max
    paths:
        - src
NEON);

            $boxTphp = <<<'TPHP'
<?php

declare(strict_types=1);

namespace LiveCheck;

class Box<T>
{
    public function __construct(public T $item) {}
}

/**
 * Accepts a Box<string>.
 */
function takeStringBox(Box<string> $box): string
{
    return $box->item;
}

function takePositive(positive-int $n): int
{
    return $n;
}

function mapBox<T, R>(Box<T> $box, (T) => R $fn): Box<R>
{
    return new Box<R>($fn($box->item));
}

function runChecks(): void
{
    $intBox = new Box<int>(1);
    takeStringBox($intBox);
    takePositive(-5);
    $mapped = mapBox($intBox, fn (int $n): string => (string) $n);
    takePositive($mapped->item);
}
TPHP;

            $plainPhp = <<<'PHP'
<?php

declare(strict_types=1);

namespace LiveCheck;

function plainMismatch(): int
{
    return 'not-an-int';
}
PHP;

            file_put_contents($tmpDir . '/src/Box.tphp', $boxTphp);
            file_put_contents($tmpDir . '/src/Plain.php', $plainPhp);

            if (! @symlink($repoRoot . '/vendor', $tmpDir . '/vendor')) {
                if (\DIRECTORY_SEPARATOR === '\\') {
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
            }

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            $exitCode = (new CheckCommand($tmpDir))->execute([
                'check',
                '--tool=phpstan',
                '--format=json',
                '--shadow-dir=' . $shadowDir,
                '--fresh',
                '--',
                '--configuration=phpstan.neon',
            ], $out, $err);

            rewind($out);
            $rawJson = (string) stream_get_contents($out);
            $payload = json_decode($rawJson, true);

            fclose($out);
            fclose($err);

            expect($exitCode)->toBe(1)
                ->and($payload)->toBeArray()
                ->and($payload['tool'])->toBe('phpstan')
                ->and($payload['ok'])->toBeFalse()
            ;

            $lines = explode("\n", $boxTphp);
            $lineOf = static function (string $needle) use ($lines): int {
                foreach ($lines as $idx => $text) {
                    if (str_contains($text, $needle)) {
                        return $idx + 1;
                    }
                }

                throw new RuntimeException("Needle not found: {$needle}");
            };

            /** @var list<array{file: string, line: int, column: int, severity: 'error'|'warning', code: string, source: string, message: string}> $diags */
            $diags = $payload['diagnostics'];
            $boxDiags = array_values(array_filter($diags, static fn (array $d): bool => $d['file'] === 'src/Box.tphp'));
            $plainDiags = array_values(array_filter($diags, static fn (array $d): bool => $d['file'] === 'src/Plain.php'));

            $boxLines = array_column($boxDiags, 'line');
            expect($boxLines)->toContain($lineOf('takeStringBox($intBox);'))
                ->and($boxLines)->toContain($lineOf('takePositive(-5);'))
                ->and($boxLines)->toContain($lineOf('takePositive($mapped->item);'))
                ->and($plainDiags)->toHaveCount(1)
                ->and($plainDiags[0]['line'])->toBe(9)
            ;

            $cleanFile = $tmpDir . '/src/Clean.php';
            file_put_contents($cleanFile, "<?php\n\ndeclare(strict_types=1);\n\nfunction checkOk(int \$x): int { return \$x; }\n");

            $outClean = fopen('php://memory', 'r+');
            $errClean = fopen('php://memory', 'r+');
            /** @var resource $outClean */
            /** @var resource $errClean */

            $cleanCode = (new CheckCommand($tmpDir))->execute([
                'check',
                '--tool=phpstan',
                '--shadow-dir=' . $shadowDir,
                'src/Clean.php',
            ], $outClean, $errClean);

            expect($cleanCode)->toBe(0);
            fclose($outClean);
            fclose($errClean);
        } finally {
            $vendorLink = $tmpDir . '/vendor';
            if (is_link($vendorLink)) {
                @unlink($vendorLink);
            } elseif (\DIRECTORY_SEPARATOR === '\\' && is_dir($vendorLink)) {
                @rmdir($vendorLink);
            }
            checkTestRemoveDir($tmpDir);
            checkTestRemoveDir($shadowDir);
        }
    });

    test('ShadowChecker remaps Windows backslash and verbatim paths back to real .tphp files and line numbers', function () {
        $tmpDir = checkTestCreateDir('tphp-check-win-remap');
        $shadowDir = checkTestCreateDir('tphp-check-win-shadow');

        try {
            mkdir($tmpDir . '/app/Collection', 0777, true);
            $tphpSrc = "<?php\n\nnamespace App\\Collection;\n\nclass Collection<TKey of array-key, TValue>\n{\n    public static function make(): static\n    {\n        return new static();\n    }\n}\n";
            $tphpFile = $tmpDir . '/app/Collection/Collection.tphp';
            $shadowPhp = $shadowDir . '/app/Collection/Collection.php';
            file_put_contents($tphpFile, $tphpSrc);

            $expanded = TypePHP\Lang\Lang::transpileWithMap($tphpSrc, $tphpFile, tolerant: true, lspMode: true)->code;
            mkdir(\dirname($shadowPhp), 0777, true);
            file_put_contents($shadowPhp, $expanded);

            $genLines = explode("\n", $expanded);
            $genNewStaticLine = (int) array_search('        return new static();', $genLines, true) + 1;

            $backslashPath = str_replace('/', '\\', $shadowPhp);
            $checker = new ShadowChecker();
            $remapped = $checker->remapDiagnostics(
                [
                    [
                        'file' => $backslashPath,
                        'line' => $genNewStaticLine,
                        'column' => 0,
                        'severity' => 'error',
                        'code' => 'new.static',
                        'source' => 'phpstan',
                        'message' => 'Unsafe usage of new static().',
                    ],
                    [
                        'file' => '\\\\?\\' . $backslashPath,
                        'line' => $genNewStaticLine,
                        'column' => 0,
                        'severity' => 'error',
                        'code' => 'new.static',
                        'source' => 'phpstan',
                        'message' => 'Unsafe usage of new static().',
                    ],
                ],
                $tmpDir,
                $shadowDir,
            );

            expect($remapped[0]['file'])->toBe('app/Collection/Collection.tphp')
                ->and($remapped[0]['line'])->toBe(9)
                ->and($remapped[1]['file'])->toBe('app/Collection/Collection.tphp')
                ->and($remapped[1]['line'])->toBe(9)
            ;
        } finally {
            checkTestRemoveDir($tmpDir);
            checkTestRemoveDir($shadowDir);
        }
    });

    test('CheckProgressRenderer draws sync/analyze/remap progress frames and clears cleanly before final output', function () {
        $stream = fopen('php://memory', 'r+');
        expect($stream)->not()->toBeFalse();
        /** @var resource $stream */

        $renderer = new CheckProgressRenderer($stream);
        $renderer->handle(['phase' => 'sync', 'done' => 1, 'total' => 2]);
        $renderer->handle(['phase' => 'sync', 'done' => 2, 'total' => 2]);
        $renderer->clear();

        rewind($stream);
        $raw = (string) stream_get_contents($stream);
        fclose($stream);

        expect($raw)->toContain('Syncing')
            ->and($raw)->toContain('50%')
            ->and($raw)->toContain('100%')
            ->and($raw)->toContain('(2/2 files)')
            ->and($raw)->toEndWith("\r\033[2K")
        ;

        $tmpDir = checkTestCreateDir('tphp-check-progress');
        $shadowDir = checkTestCreateDir('tphp-check-progress-shadow');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Ok.tphp', "<?php\n\nfunction ok(): int { return 1; }\n");

            $phases = [];
            $fake = new class () implements AnalyzerAdapter {
                public function name(): string
                {
                    return 'fake';
                }

                public function installHint(): string
                {
                    return 'install fake';
                }

                public function hasConfig(string $projectRoot): bool
                {
                    return true;
                }

                public function detectBinary(string $projectRoot): ?string
                {
                    return \PHP_BINARY;
                }

                public function buildCommand(string $binary, array $paths, array $extraArgs): array
                {
                    return [$binary, '-r', 'echo "[]";'];
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    return ['ok' => true, 'diagnostics' => [], 'error' => null];
                }
            };

            $checker = new ShadowChecker([$fake]);
            $res = $checker->check(
                projectRoot: $tmpDir,
                tool: 'fake',
                shadowDirOverride: $shadowDir,
                onProgress: static function (array $event) use (&$phases): void {
                    $phases[] = $event['phase'];
                },
            );

            expect($res['checkedFiles'])->toBe(1)
                ->and($res['durationMs'])->toBeGreaterThanOrEqual(0)
                ->and($phases)->toContain('sync')
                ->and($phases)->toContain('analyze')
                ->and($phases)->toContain('done')
            ;

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */
            expect((new CheckCommand($tmpDir, $checker))->execute(['check', '--no-progress', '--shadow-dir=' . $shadowDir], $out, $err))->toBe(0);
            rewind($err);
            expect((string) stream_get_contents($err))->toBe('');
            fclose($out);
            fclose($err);
        } finally {
            checkTestRemoveDir($tmpDir);
            checkTestRemoveDir($shadowDir);
        }
    });
});
