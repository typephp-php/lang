<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Check\AnalyzerAdapter;
use TypePHP\Lang\Internal\Check\ShadowChecker;
use TypePHP\Lang\Internal\Cli\BuildCommand;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function buildCheckTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

/**
 * @param list<array{file: string, line: int, column: int, severity: 'error'|'warning', code: string, source: string, message: string}> $diagnostics
 */
function makeBuildGuardAdapter(bool $ok = true, array $diagnostics = [], ?string $error = null): AnalyzerAdapter
{
    return new class ($ok, $diagnostics, $error) implements AnalyzerAdapter {
        /**
         * @param list<array{file: string, line: int, column: int, severity: 'error'|'warning', code: string, source: string, message: string}> $diagnostics
         */
        public function __construct(
            private readonly bool $ok,
            private readonly array $diagnostics,
            private readonly ?string $error,
        ) {
        }

        public function name(): string
        {
            return 'fake';
        }

        public function installHint(): string
        {
            return 'install fake';
        }

        public function requiresConfig(): bool
        {
            return false;
        }

        public function hasConfig(string $projectRoot, array $extraArgs = []): bool
        {
            return true;
        }

        public function missingConfigHint(string $suggestedPath): string
        {
            return '';
        }

        public function detectBinary(string $projectRoot): ?string
        {
            return \PHP_BINARY;
        }

        public function configuredPaths(string $projectRoot, array $extraArgs = []): array
        {
            return ['src'];
        }

        public function prepareConfigContent(string $relativePath, string $content): string
        {
            return $content;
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
            return false;
        }

        public function buildCommand(string $binary, array $paths, array $extraArgs): array
        {
            return [$binary, '-r', 'echo "ok";'];
        }

        public function parseOutput(string $stdout, string $stderr, int $exitCode): array
        {
            return [
                'ok' => $this->ok,
                'diagnostics' => $this->diagnostics,
                'error' => $this->error,
            ];
        }
    };
}

describe('`tphp build --check` & `lang.check_before_build` Compile Guard', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('defaults lang.check_before_build to false, normalizes config overrides, and prevents extensions from overriding it', function () {
        $tmpDir = buildCheckTempDir('tphp-build-check-cfg');

        try {
            $extClass = 'TestCheckBeforeBuildExt_' . bin2hex(random_bytes(4));
            eval(<<<PHP
final class {$extClass} implements \\TypePHP\\Extension\\ExtensionInterface
{
    public function getConfig(): array
    {
        return [
            'lang' => [
                'paths' => ['vendor/acme/lib/src/**'],
                'check_before_build' => true,
            ],
        ];
    }
}
PHP);

            file_put_contents($tmpDir . '/typephp.php', <<<PHP
<?php

return [
    'extensions' => ['{$extClass}'],
    'lang' => [
        'paths' => ['src/**'],
    ],
];
PHP);

            Config::setProjectRoot($tmpDir);
            expect(Config::shouldCheckBeforeBuild())->toBeFalse()
                ->and(Lang::getConfig()['check_before_build'])->toBeFalse()
            ;

            Lang::setConfig(['check_before_build' => true]);
            expect(Config::shouldCheckBeforeBuild())->toBeTrue();

            Lang::setConfig(['check_before_build' => 'not-a-bool']);
            expect(Config::shouldCheckBeforeBuild())->toBeTrue();

            Lang::setConfig(['check_before_build' => false]);
            expect(Config::shouldCheckBeforeBuild())->toBeFalse();
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('aborts build with zero side effects (no dist/, no --init-bridge writes, no hooks) when --check fails, and builds cleanly when it passes', function () {
        $tmpDir = buildCheckTempDir('tphp-build-check-guard');
        $outFail = fopen('php://memory', 'r+');
        $errFail = fopen('php://memory', 'r+');
        $outPass = fopen('php://memory', 'r+');
        $errPass = fopen('php://memory', 'r+');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $composerRaw = (string) json_encode(['autoload' => ['psr-4' => ['Guard\\' => 'src/']]], \JSON_PRETTY_PRINT);
            file_put_contents($tmpDir . '/composer.json', $composerRaw);
            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\n\nnamespace Guard;\n\nclass Box<T> {}\n");

            $hookCalls = 0;
            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'hooks' => [
                    'after_build' => [
                        static function () use (&$hookCalls): void {
                            $hookCalls++;
                        },
                    ],
                ],
            ]);

            $failingChecker = new ShadowChecker([
                makeBuildGuardAdapter(ok: true, diagnostics: [[
                    'file' => 'src/Box.php',
                    'line' => 5,
                    'column' => 0,
                    'severity' => 'error',
                    'code' => 'argument.type',
                    'source' => 'fake',
                    'message' => 'Parameter #1 expects int, string given.',
                ]]),
            ]);

            $failCode = (new BuildCommand($failingChecker))->execute(
                ['build', '--check', '--init-bridge', '--no-progress'],
                $outFail,
                $errFail,
            );
            rewind($outFail);
            rewind($errFail);
            $failOutPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($outFail)) ?? '';
            $failErrPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($errFail)) ?? '';

            expect($failCode)->toBe(1)
                ->and($failOutPlain)->toContain('src/Box.tphp:5')
                ->and($failOutPlain)->toContain('Parameter #1 expects int, string given.')
                ->and($failErrPlain)->toContain('Build aborted due to static analysis errors.')
                ->and(is_dir($tmpDir . '/dist'))->toBeFalse()
                ->and(is_file($tmpDir . '/tphp_autoload.php'))->toBeFalse()
                ->and((string) file_get_contents($tmpDir . '/composer.json'))->toBe($composerRaw)
                ->and($hookCalls)->toBe(0)
            ;

            $passingChecker = new ShadowChecker([makeBuildGuardAdapter(ok: true)]);
            $passCode = (new BuildCommand($passingChecker))->execute(
                ['build', '--check', '--no-progress'],
                $outPass,
                $errPass,
            );
            rewind($outPass);
            $passOutPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($outPass)) ?? '';

            expect($passCode)->toBe(0)
                ->and($passOutPlain)->toContain('Check passed')
                ->and($passOutPlain)->toContain('fake')
                ->and($passOutPlain)->toContain('Build complete')
                ->and(is_file($tmpDir . '/dist/src/Box.php'))->toBeTrue()
                ->and($hookCalls)->toBe(1)
            ;
        } finally {
            fclose($outFail);
            fclose($errFail);
            fclose($outPass);
            fclose($errPass);
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::cleanShadowWorkspaces($tmpDir);
        }
    });

    test('honors lang.check_before_build => true automatically and lets --no-check bypass it', function () {
        $tmpDir = buildCheckTempDir('tphp-build-check-nocheck');
        $out1 = fopen('php://memory', 'r+');
        $err1 = fopen('php://memory', 'r+');
        $out2 = fopen('php://memory', 'r+');
        $err2 = fopen('php://memory', 'r+');
        $helpOut = fopen('php://memory', 'r+');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/App.tphp', "<?php\n\nnamespace GuardCfg;\n\nclass App {}\n");
            file_put_contents($tmpDir . '/typephp.php', <<<'PHP'
<?php

return [
    'lang' => [
        'paths' => ['src/**'],
        'out_dir' => 'dist',
        'check_before_build' => true,
    ],
];
PHP);

            Config::setProjectRoot($tmpDir);

            $errorChecker = new ShadowChecker([
                makeBuildGuardAdapter(ok: false, error: 'Analyzer failed to start.'),
            ]);

            $blockedCode = (new BuildCommand($errorChecker))->execute(['build', '--no-progress'], $out1, $err1);
            rewind($err1);
            $errPlain = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($err1)) ?? '';

            expect($blockedCode)->toBe(1)
                ->and($errPlain)->toContain('Analyzer failed to start.')
                ->and(is_dir($tmpDir . '/dist'))->toBeFalse()
            ;

            $bypassCode = (new BuildCommand($errorChecker))->execute(['build', '--no-check', '--no-progress'], $out2, $err2);
            expect($bypassCode)->toBe(0)
                ->and(is_file($tmpDir . '/dist/src/App.php'))->toBeTrue()
            ;

            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('--check/--no-check');
        } finally {
            fclose($out1);
            fclose($err1);
            fclose($out2);
            fclose($err2);
            fclose($helpOut);
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::cleanShadowWorkspaces($tmpDir);
        }
    });

    test('runs live PHPStan via `tphp build --check`, blocking broken code and compiling once fixed', function () {
        $repoRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../..'));
        if (! is_file($repoRoot . '/vendor/phpstan/phpstan/phpstan')) {
            $this->markTestSkipped('phpstan not installed in vendor/');
        }

        $tmpDir = buildCheckTempDir('tphp-build-check-live');
        $outFail = fopen('php://memory', 'r+');
        $errFail = fopen('php://memory', 'r+');
        $outPass = fopen('php://memory', 'r+');
        $errPass = fopen('php://memory', 'r+');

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

            file_put_contents($tmpDir . '/phpstan.neon', <<<'NEON'
parameters:
    level: max
    paths:
        - src
NEON);

            $calcFile = $tmpDir . '/src/Calc.tphp';
            file_put_contents($calcFile, <<<'TPHP'
<?php

namespace LiveBuildCheck;

function takePositive(positive-int $n): int
{
    return $n;
}

echo takePositive(-5);
TPHP);

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
            ]);

            $failCode = CommandRunner::run(['build', '--check', '--no-progress'], $outFail, $errFail);
            rewind($outFail);
            rewind($errFail);
            $failOut = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($outFail)) ?? '';
            $failErr = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($errFail)) ?? '';

            expect($failCode)->toBe(1)
                ->and($failOut)->toContain('src/Calc.tphp:10')
                ->and($failErr)->toContain('Build aborted due to static analysis errors.')
                ->and(is_dir($tmpDir . '/dist'))->toBeFalse()
            ;

            file_put_contents($calcFile, <<<'TPHP'
<?php

namespace LiveBuildCheck;

function takePositive(positive-int $n): int
{
    return $n;
}

echo takePositive(5);
TPHP);

            $passCode = CommandRunner::run(['build', '--check', '--no-progress'], $outPass, $errPass);
            rewind($outPass);
            rewind($errPass);
            $passOut = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($outPass)) ?? '';
            $passErr = preg_replace('/\x1b\[[0-9;]*m/', '', (string) stream_get_contents($errPass)) ?? '';

            expect($passCode)->toBe(0, "STDOUT:\n{$passOut}\nSTDERR:\n{$passErr}")
                ->and($passOut)->toContain('Check passed')
                ->and($passOut)->toContain('phpstan')
                ->and($passOut)->toContain('Build complete')
                ->and(is_file($tmpDir . '/dist/src/Calc.php'))->toBeTrue()
            ;
        } finally {
            $vendorLink = $tmpDir . '/vendor';
            if (\DIRECTORY_SEPARATOR === '\\' && is_dir($vendorLink)) {
                @rmdir($vendorLink);
            } elseif (is_link($vendorLink)) {
                @unlink($vendorLink);
            }
            fclose($outFail);
            fclose($errFail);
            fclose($outPass);
            fclose($errPass);
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
            ShadowWorkspace::cleanShadowWorkspaces($tmpDir);
        }
    });
});
