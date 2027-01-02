<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Check\AnalyzerAdapter;
use TypePHP\Lang\Internal\Check\CheckOutputFormatter;
use TypePHP\Lang\Internal\Check\CheckProgressRenderer;
use TypePHP\Lang\Internal\Check\PhpStanAdapter;
use TypePHP\Lang\Internal\Check\ShadowChecker;
use TypePHP\Lang\Internal\Cli\CheckCommand;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Tests\Support\TempWorkspace;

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
            ->and($plain)->toContain('phpstan · 1.42s')
            ->and($plain)->toContain('Paths  src/')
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
            ->and($cleanPlain)->not()->toContain('Paths  ')
        ;

        $json = json_decode(CheckOutputFormatter::format('json', 'phpstan', $diags, true), true);
        expect($json['tool'])->toBe('phpstan')
            ->and($json['ok'])->toBeFalse()
            ->and($json['diagnostics'])->toBe($diags)
        ;

        $github = CheckOutputFormatter::format('github', 'phpstan', [$diags[1]], true);
        expect($github)->toBe("::error file=src/Box.tphp,line=10,col=5,title=argument.type::Line 1%0A100%25 wrong\n");
    });

    test('CheckOutputFormatter wraps long diagnostic messages inside the left rail and scales divider rule width', function () {
        $longDiag = [[
            'file' => 'app/Http/Controllers/Web/UserController.tphp',
            'line' => 93,
            'column' => 0,
            'severity' => 'error',
            'code' => 'argument.type',
            'source' => 'phpstan',
            'message' => 'Parameter #2 $data of method App\Services\UserService::createUser() expects array{role?: string, owner_id?: int|null, manager_id?: int|null, username: string, email?: string|null, password: string, phone_number: string, first_name: string, ...}, App\Http\Controllers\Web\CreateUserData given.',
        ]];

        foreach ([68, 100] as $width) {
            $rendered = CheckOutputFormatter::format('text', 'phpstan', $longDiag, true, durationMs: 4140, maxWidth: $width);
            $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $rendered) ?? $rendered;
            $lines = explode("\n", $plain);

            $expectedRule = '  ' . str_repeat('─', min($width - 4, 100));
            expect($plain)->toContain($expectedRule)
                ->and($plain)->toContain('app/Http/Controllers/Web/UserController.tphp:93')
                ->and($plain)->toContain('[argument.type]')
            ;

            $inBox = false;
            $wrappedCount = 0;
            foreach ($lines as $line) {
                if (str_starts_with($line, '  ╭─')) {
                    $inBox = true;

                    continue;
                }
                if (str_starts_with($line, '  ╰─')) {
                    $inBox = false;

                    continue;
                }
                if ($inBox) {
                    expect(str_starts_with($line, '  │  '))->toBeTrue("Box line lost left rail at width {$width}: {$line}")
                        ->and(mb_strwidth($line, 'UTF-8') <= $width || str_contains($line, 'UserController.tphp:93'))->toBeTrue("Box line overflowed width {$width}: {$line}")
                    ;
                    if (str_starts_with($line, '  │     ') && ! str_contains($line, 'UserController.tphp:93') && ! str_contains($line, '[argument.type]') && ! str_contains($line, '1 error')) {
                        $wrappedCount++;
                    }
                }
            }

            expect($wrappedCount)->toBeGreaterThanOrEqual(2);
        }

        $prevCols = getenv('COLUMNS');
        putenv('COLUMNS=72');

        try {
            $envRendered = CheckOutputFormatter::format('text', 'phpstan', $longDiag, true);
            $envPlain = preg_replace('/\x1b\[[0-9;]*m/', '', $envRendered) ?? $envRendered;
            expect($envPlain)->toContain('  ' . str_repeat('─', 68));
        } finally {
            putenv($prevCols === false ? 'COLUMNS' : ('COLUMNS=' . $prevCols));
        }

        $narrowLoc = [[
            'file' => 'app/Http/Controllers/Web/UserController.tphp',
            'line' => 93,
            'column' => 12,
            'severity' => 'error',
            'code' => 'argument.type',
            'source' => 'phpstan',
            'message' => 'Short error',
        ]];
        $narrowOut = preg_replace('/\x1b\[[0-9;]*m/', '', CheckOutputFormatter::format('text', 'phpstan', $narrowLoc, true, maxWidth: 60)) ?? '';
        expect($narrowOut)->toContain("  │     app/Http/Controllers/Web/UserController.tphp:93:12\n  │     [argument.type]\n");
    });

    test('ShadowChecker stays analyzer-agnostic with custom adapters, mirrors configs, isolates TranspileErrors, and validates CLI flags', function () {
        $tmpDir = TempWorkspace::create('tphp-check-custom')->root;
        $shadowDir = TempWorkspace::create('tphp-check-custom-shadow')->root;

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

                public function hasConfig(string $projectRoot, array $extraArgs = []): bool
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

                public function missingConfigHint(string $suggestedPath): string
                {
                    return "No config found for {$suggestedPath}";
                }

                public function configuredPaths(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function prepareConfigContent(string $relativePath, string $content): string
                {
                    return $content;
                }

                public function requiresConfig(): bool
                {
                    return false;
                }

                public function extraShadowFiles(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function preservedShadowDirs(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function isCacheableInvocation(array $extraArgs): bool
                {
                    return true;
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

                public function hasConfig(string $projectRoot, array $extraArgs = []): bool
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

                public function missingConfigHint(string $suggestedPath): string
                {
                    return "No config found for {$suggestedPath}";
                }

                public function configuredPaths(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function prepareConfigContent(string $relativePath, string $content): string
                {
                    return $content;
                }

                public function requiresConfig(): bool
                {
                    return false;
                }

                public function extraShadowFiles(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function preservedShadowDirs(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function isCacheableInvocation(array $extraArgs): bool
                {
                    return true;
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
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
        }
    });

    test('runs real PHPStan live via `tphp check --tool=phpstan` and reports exact .tphp lines across multi-tag PHPDocs and plain .php', function () {
        $repoRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../..'));
        $phpstanBin = $repoRoot . '/vendor/phpstan/phpstan/phpstan';
        if (! is_file($phpstanBin)) {
            $this->markTestSkipped('phpstan not installed in vendor/');
        }

        $tmpDir = TempWorkspace::create('tphp-check-live')->root;
        $shadowDir = TempWorkspace::create('tphp-check-live-shadow')->root;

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
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
        }
    });

    test('ShadowChecker remaps Windows backslash and verbatim paths back to real .tphp files and line numbers', function () {
        $tmpDir = TempWorkspace::create('tphp-check-win-remap')->root;
        $shadowDir = TempWorkspace::create('tphp-check-win-shadow')->root;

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
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
        }
    });

    test('CheckProgressRenderer draws sync/analyze/remap progress frames and clears cleanly before final output', function () {
        $stream = fopen('php://memory', 'r+');
        expect($stream)->not()->toBeFalse();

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

        $tmpDir = TempWorkspace::create('tphp-check-progress')->root;
        $shadowDir = TempWorkspace::create('tphp-check-progress-shadow')->root;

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

                public function hasConfig(string $projectRoot, array $extraArgs = []): bool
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

                public function missingConfigHint(string $suggestedPath): string
                {
                    return "No config found for {$suggestedPath}";
                }

                public function configuredPaths(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function prepareConfigContent(string $relativePath, string $content): string
                {
                    return $content;
                }

                public function requiresConfig(): bool
                {
                    return false;
                }

                public function extraShadowFiles(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function preservedShadowDirs(string $projectRoot, array $extraArgs = []): array
                {
                    return [];
                }

                public function isCacheableInvocation(array $extraArgs): bool
                {
                    return true;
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
            expect((new CheckCommand($tmpDir, $checker))->execute(['check', '--no-progress', '--shadow-dir=' . $shadowDir], $out, $err))->toBe(0);
            rewind($err);
            expect((string) stream_get_contents($err))->toBe('');
            fclose($out);
            fclose($err);
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
        }
    });

    test('PhpStanAdapter rewrites .tphp suffixes to .php in shadow NEON configs and baselines without altering messages, comments, or unrelated keys', function () {
        $adapter = new PhpStanAdapter();

        $baseline = "parameters:\r\n\tignoreErrors:\r\n\t\t-\r\n\t\t\tmessage: '#Error in src/Foo\\.tphp#'\r\n\t\t\tidentifier: argument.type\r\n\t\t\tcount: 1\r\n\t\t\tpath: app/Collection/Collection.tphp # note\r\n\t\t-\r\n\t\t\tmessage: '#bar#'\r\n\t\t\tpath: 'app\\Models\\User.TPHP'\r\n";
        $rewrittenBaseline = $adapter->prepareConfigContent('phpstan-baseline.neon', $baseline);

        expect($rewrittenBaseline)->toContain("\r\n")
            ->and($rewrittenBaseline)->toContain("message: '#Error in src/Foo\\.tphp#'")
            ->and($rewrittenBaseline)->toContain('path: app/Collection/Collection.php # note')
            ->and($rewrittenBaseline)->toContain("path: 'app\\Models\\User.php'")
        ;

        $neon = <<<'NEON'
parameters:
    level: max
    # path: src/Commented.tphp
    fileExtensions: [php, tphp]
    paths: [src/Inline.tphp, 'src/Other.tphp', src/foo.tphp.bak]
    excludePaths:
        analyse:
            - src/Legacy.tphp
        analyseAndScan:
            - "src/Gen/*.tphp" # wildcard
        otherKey:
            - src/Keep.tphp
    scanFiles:
        - src/Scan.tphp
    bootstrapFiles:
        - src/Boot.tphp
NEON;

        $rewrittenNeon = $adapter->prepareConfigContent('phpstan.neon.dist', $neon);

        expect($rewrittenNeon)->toContain('# path: src/Commented.tphp')
            ->and($rewrittenNeon)->toContain('fileExtensions: [php, tphp]')
            ->and($rewrittenNeon)->toContain("paths: [src/Inline.php, 'src/Other.php', src/foo.tphp.bak]")
            ->and($rewrittenNeon)->toContain('- src/Legacy.php')
            ->and($rewrittenNeon)->toContain('- "src/Gen/*.php" # wildcard')
            ->and($rewrittenNeon)->toContain('- src/Keep.tphp')
            ->and($rewrittenNeon)->toContain('- src/Scan.php')
            ->and($rewrittenNeon)->toContain('- src/Boot.php')
        ;

        $xml = '<file name="src/Box.tphp"/>';
        expect($adapter->prepareConfigContent('psalm.xml', $xml))->toBe($xml);
    });

    test('live `tphp check` honors phpstan.neon.dist and phpstan-baseline.neon entries using native .tphp paths', function () {
        $repoRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../..'));
        if (! is_file($repoRoot . '/vendor/phpstan/phpstan/phpstan')) {
            $this->markTestSkipped('phpstan not installed in vendor/');
        }

        $tmpDir = TempWorkspace::create('tphp-check-baseline')->root;
        $shadowDir = TempWorkspace::create('tphp-check-baseline-shadow')->root;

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

            file_put_contents($tmpDir . '/phpstan.neon.dist', <<<'NEON'
includes:
    - phpstan-baseline.neon

parameters:
    level: max
    paths:
        - src
NEON);

            $baselineRaw = <<<'NEON'
parameters:
	ignoreErrors:
		-
			message: '#^Function LiveBaseline\\ignoredMismatch\(\) should return int but returns string\.$#'
			identifier: return.type
			count: 1
			path: src/Ignored.tphp
NEON;
            file_put_contents($tmpDir . '/phpstan-baseline.neon', $baselineRaw);
            file_put_contents($tmpDir . '/src/Ignored.tphp', "<?php\n\nnamespace LiveBaseline;\n\nfunction ignoredMismatch(): int\n{\n    return 'baselined';\n}\n");
            file_put_contents($tmpDir . '/src/Active.tphp', "<?php\n\nnamespace LiveBaseline;\n\nfunction activeMismatch(): int\n{\n    return 'still-reported';\n}\n");

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');

            $exitCode = (new CheckCommand($tmpDir))->execute([
                'check',
                '--tool=phpstan',
                '--format=json',
                '--shadow-dir=' . $shadowDir,
                '--fresh',
            ], $out, $err);

            rewind($out);
            $payload = json_decode((string) stream_get_contents($out), true);
            fclose($out);
            fclose($err);

            expect($exitCode)->toBe(1)
                ->and($payload['diagnostics'])->toHaveCount(1)
                ->and($payload['diagnostics'][0]['file'])->toBe('src/Active.tphp')
                ->and($payload['diagnostics'][0]['line'])->toBe(7)
                ->and((string) file_get_contents($tmpDir . '/phpstan-baseline.neon'))->toBe($baselineRaw)
            ;
        } finally {
            $vendorLink = $tmpDir . '/vendor';
            if (\DIRECTORY_SEPARATOR === '\\' && is_dir($vendorLink)) {
                @rmdir($vendorLink);
            } elseif (is_link($vendorLink)) {
                @unlink($vendorLink);
            }
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
        }
    });

    test('PhpStanAdapter resolves configured parameters.paths from phpstan.neon, includes, paths! overrides, and --configuration flags', function () {
        $tmpDir = TempWorkspace::create('tphp-check-paths')->root;

        try {
            mkdir($tmpDir . '/vendor/pkg', 0777, true);
            file_put_contents($tmpDir . '/vendor/pkg/ext.neon', "parameters:\n    paths:\n        - should-ignore\n");
            file_put_contents($tmpDir . '/phpstan.neon.dist', "parameters:\n    paths:\n        - app\n        - tests # unit tests\n");
            file_put_contents($tmpDir . '/phpstan.neon', "includes:\n    - vendor/pkg/ext.neon\n    - phpstan.neon.dist\nparameters:\n    paths:\n        - 'routes'\n");
            file_put_contents($tmpDir . '/custom.neon', "parameters:\n    paths!: [src, 'app/Domain']\n");

            $adapter = new PhpStanAdapter();

            expect($adapter->configuredPaths($tmpDir))->toBe(['app', 'tests', 'routes'])
                ->and($adapter->configuredPaths($tmpDir, ['--configuration=custom.neon']))->toBe(['src', 'app/Domain'])
                ->and($adapter->configuredPaths($tmpDir, ['-c', 'custom.neon']))->toBe(['src', 'app/Domain'])
            ;

            file_put_contents($tmpDir . '/phpstan.neon', "includes:\n    - phpstan.neon.dist\nparameters:\n    paths!:\n        - app/Http\n");
            expect($adapter->configuredPaths($tmpDir))->toBe(['app/Http']);
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('live `tphp check` enforces mutates typestates via @phpstan-self-out', function () {
        $repoRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../..'));
        if (! is_file($repoRoot . '/vendor/phpstan/phpstan/phpstan')) {
            $this->markTestSkipped('phpstan not installed in vendor/');
        }

        $tmpDir = TempWorkspace::create('tphp-check-mutates')->root;
        $shadowDir = TempWorkspace::create('tphp-check-mutates-shadow')->root;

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
            file_put_contents($tmpDir . '/src/Session.tphp', <<<'TPHP'
<?php

namespace LiveMutates;

class Session<TState of 'guest'|'auth' = 'guest'>
{
    public function login(): void mutates <'auth'> {}

    public function logout(): void mutates <'guest'> {}
}

function requireAuth(Session<'auth'> $session): void {}

function demo(): void
{
    $s = new Session<'guest'>();
    $s->login();
    requireAuth($s);

    $s->logout();
    requireAuth($s);
}
TPHP);

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');

            $exitCode = (new CheckCommand($tmpDir))->execute([
                'check',
                '--tool=phpstan',
                '--format=json',
                '--shadow-dir=' . $shadowDir,
                '--fresh',
            ], $out, $err);

            rewind($out);
            $payload = json_decode((string) stream_get_contents($out), true);
            fclose($out);
            fclose($err);

            expect($exitCode)->toBe(1)
                ->and($payload['diagnostics'])->toHaveCount(1)
                ->and($payload['diagnostics'][0]['file'])->toBe('src/Session.tphp')
                ->and($payload['diagnostics'][0]['line'])->toBe(21)
            ;
        } finally {
            $vendorLink = $tmpDir . '/vendor';
            if (\DIRECTORY_SEPARATOR === '\\' && is_dir($vendorLink)) {
                @rmdir($vendorLink);
            } elseif (is_link($vendorLink)) {
                @unlink($vendorLink);
            }
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
        }
    });

    test('tphp check fails fast with clear install guidance when no static analyzer is installed', function () {
        $tmpDir = TempWorkspace::create('tphp-check-no-analyzer')->root;
        $shadowDir = TempWorkspace::create('tphp-check-no-analyzer-shadow')->root;
        ShadowWorkspace::deleteDirectorySafe($shadowDir);
        $prevPath = getenv('PATH');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\n\nclass Box<T> {}\n");
            putenv('PATH=' . $tmpDir . '/empty-bin');

            $checker = new ShadowChecker();

            $auto = $checker->check($tmpDir, 'auto', [], [], $shadowDir);
            expect($auto['ok'])->toBeFalse()
                ->and($auto['exitCode'])->toBe(1)
                ->and($auto['tool'])->toBe('')
                ->and($auto['error'])->toContain('No supported static analyzer found')
                ->and($auto['error'])->toContain('composer require --dev phpstan/phpstan')
                ->and(is_dir($shadowDir))->toBeFalse()
            ;

            $explicit = $checker->check($tmpDir, 'phpstan', [], [], $shadowDir);
            expect($explicit['ok'])->toBeFalse()
                ->and($explicit['exitCode'])->toBe(1)
                ->and($explicit['tool'])->toBe('phpstan')
                ->and($explicit['error'])->toContain("Could not locate 'phpstan'")
            ;

            $unknown = $checker->check($tmpDir, 'nonexistent', [], [], $shadowDir);
            expect($unknown['ok'])->toBeFalse()
                ->and($unknown['exitCode'])->toBe(1)
                ->and($unknown['error'])->toContain("Unknown analyzer 'nonexistent'")
                ->and($unknown['error'])->toContain('phpstan')
            ;

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            $cmd = new CheckCommand($tmpDir, $checker);

            expect($cmd->execute(['check', '--format=json', '--shadow-dir=' . $shadowDir], $out, $err))->toBe(1);
            rewind($out);
            $json = json_decode((string) stream_get_contents($out), true);
            expect($json['ok'])->toBeFalse()
                ->and($json['error'])->toContain('No supported static analyzer found')
            ;

            $ghOut = fopen('php://memory', 'r+');
            expect($cmd->execute(['check', '--format=github', '--shadow-dir=' . $shadowDir], $ghOut, $err))->toBe(1);
            rewind($ghOut);
            expect((string) stream_get_contents($ghOut))->toContain('::error::No supported static analyzer found.');

            fclose($out);
            fclose($ghOut);
            fclose($err);
        } finally {
            if ($prevPath === false) {
                putenv('PATH');
            } else {
                putenv('PATH=' . $prevPath);
            }
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
        }
    });

    test('tphp check fails fast with a helpful hint when no analyzer config and no paths exist, and runs cleanly when explicit paths are given', function () {
        $repoRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../..'));
        if (! is_file($repoRoot . '/vendor/phpstan/phpstan/phpstan')) {
            $this->markTestSkipped('phpstan not installed in vendor/');
        }

        $tmpDir = TempWorkspace::create('tphp-check-noconfig')->root;
        $shadowDir = TempWorkspace::create('tphp-check-noconfig-shadow')->root;
        ShadowWorkspace::deleteDirectorySafe($shadowDir);

        try {
            mkdir($tmpDir . '/app', 0777, true);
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

            file_put_contents($tmpDir . '/app/Calc.tphp', <<<'TPHP'
<?php

namespace NoConfigCheck;

function takePositive(positive-int $n): int
{
    return $n;
}

takePositive(-5);
TPHP);

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');

            $noPathCode = (new CheckCommand($tmpDir))->execute([
                'check',
                '--no-progress',
                '--shadow-dir=' . $shadowDir,
            ], $out, $err);
            rewind($err);
            $errPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($err)) ?? '';

            expect($noPathCode)->toBe(1)
                ->and(is_dir($shadowDir))->toBeFalse()
                ->and($errPlain)->toContain('No phpstan configuration found and no paths were given.')
                ->and($errPlain)->toContain("Create a 'phpstan.neon'")
                ->and($errPlain)->toContain('    tphp check app -- --level=max')
            ;

            $explicitOut = fopen('php://memory', 'r+');
            $explicitErr = fopen('php://memory', 'r+');

            $explicitCode = (new CheckCommand($tmpDir))->execute([
                'check',
                '--no-progress',
                '--shadow-dir=' . $shadowDir,
                'app',
                '--',
                '--level=max',
            ], $explicitOut, $explicitErr);
            rewind($explicitOut);
            $explicitPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($explicitOut)) ?? '';

            expect($explicitCode)->toBe(1)
                ->and($explicitPlain)->toContain('Paths  app')
                ->and($explicitPlain)->toContain('app/Calc.tphp:10')
                ->and($explicitPlain)->toContain('FAIL')
            ;

            fclose($out);
            fclose($err);
            fclose($explicitOut);
            fclose($explicitErr);
        } finally {
            $vendorLink = $tmpDir . '/vendor';
            if (\DIRECTORY_SEPARATOR === '\\' && is_dir($vendorLink)) {
                @rmdir($vendorLink);
            } elseif (is_link($vendorLink)) {
                @unlink($vendorLink);
            }
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
        }
    });
});
