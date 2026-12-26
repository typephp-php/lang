<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Check\AnalyzerAdapter;
use TypePHP\Lang\Internal\Check\ShadowChecker;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;

function shadowAutoloadTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('TDD: ShadowChecker Bootstrap Autoloading for Larastan / PHPStan Subprocesses', function () {
    test('1. writes .tphp-check-autoload.php across cold and warm manifest runs, passes TPHP_CHECK_AUTOLOAD to analyzer, and cleans up when no .tphp files remain', function () {
        $projectDir = shadowAutoloadTempDir('tphp-chk-auto-proj');
        $shadowDir = shadowAutoloadTempDir('tphp-chk-auto-shadow');

        try {
            mkdir($projectDir . '/app/Providers', 0777, true);
            $providerFile = $projectDir . '/app/Providers/AppServiceProvider.tphp';
            file_put_contents($providerFile, <<<'TPHP'
<?php

namespace AutoDemo\Providers;

class AppServiceProvider
{
    public static function bootValue(positive-int $n): positive-int
    {
        return $n;
    }
}
TPHP);
            touch($providerFile, time() - 120);

            $envCaptureAdapter = new class () implements AnalyzerAdapter {
                public function name(): string
                {
                    return 'envcheck';
                }

                public function installHint(): string
                {
                    return 'install envcheck';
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
                    return ['app'];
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

                public function buildCommand(string $binary, array $paths, array $extraArgs): array
                {
                    return [
                        $binary,
                        '-r',
                        'echo (string) getenv("TPHP_CHECK_AUTOLOAD");',
                    ];
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    $path = trim($stdout);
                    if ($path === '' || ! is_file($path)) {
                        return ['ok' => false, 'diagnostics' => [], 'error' => "Missing TPHP_CHECK_AUTOLOAD: '{$stdout}'"];
                    }

                    $contents = (string) file_get_contents($path);
                    if (! str_contains($contents, 'autodemo\\\\providers\\\\appserviceprovider')) {
                        return ['ok' => false, 'diagnostics' => [], 'error' => 'Missing AppServiceProvider entry in shadow autoloader'];
                    }

                    return ['ok' => true, 'diagnostics' => [], 'error' => null];
                }
            };

            $checker = new ShadowChecker([$envCaptureAdapter]);
            $autoloadPath = $shadowDir . '/' . ShadowChecker::CHECK_AUTOLOAD_FILENAME;

            $cold = $checker->check($projectDir, 'envcheck', ['app'], [], $shadowDir);
            expect($cold['ok'])->toBeTrue($cold['error'] ?? '')
                ->and($cold['recompiledFiles'])->toBe(1)
                ->and(is_file($autoloadPath))->toBeTrue()
            ;

            $past = time() - 120;
            touch($autoloadPath, $past);
            clearstatcache(true, $autoloadPath);
            $mtimeBefore = filemtime($autoloadPath);

            $warm = $checker->check($projectDir, 'envcheck', ['app'], [], $shadowDir);
            clearstatcache(true, $autoloadPath);
            expect($warm['ok'])->toBeTrue($warm['error'] ?? '')
                ->and($warm['recompiledFiles'])->toBe(0)
                ->and($warm['skippedFiles'])->toBe(1)
                ->and(filemtime($autoloadPath))->toBe($mtimeBefore)
            ;

            unlink($providerFile);
            $noTphpAdapter = new class () implements AnalyzerAdapter {
                public function name(): string
                {
                    return 'notphp';
                }

                public function installHint(): string
                {
                    return '';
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

                public function buildCommand(string $binary, array $paths, array $extraArgs): array
                {
                    return [$binary, '-r', 'echo (string) getenv("TPHP_CHECK_AUTOLOAD");'];
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    return trim($stdout) === ''
                        ? ['ok' => true, 'diagnostics' => [], 'error' => null]
                        : ['ok' => false, 'diagnostics' => [], 'error' => 'Expected empty TPHP_CHECK_AUTOLOAD'];
                }
            };

            $emptyRes = (new ShadowChecker([$noTphpAdapter]))->check($projectDir, 'notphp', ['app'], [], $shadowDir);
            expect($emptyRes['ok'])->toBeTrue($emptyRes['error'] ?? '')
                ->and(is_file($autoloadPath))->toBeFalse()
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('2. bootstrap.php loads TPHP_CHECK_AUTOLOAD in phpstan skip mode ahead of stale Composer classmap without enabling TphpAutoloader', function () {
        $projectDir = shadowAutoloadTempDir('tphp-boot-skip-proj');
        $shadowDir = shadowAutoloadTempDir('tphp-boot-skip-shadow');
        $autoloadFile = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../vendor/autoload.php'));
        $ns = 'SkipBoot_' . bin2hex(random_bytes(3));

        try {
            mkdir($shadowDir . '/app/Providers', 0777, true);
            $shadowProvider = $shadowDir . '/app/Providers/AppServiceProvider.php';
            file_put_contents($shadowProvider, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns}\\Providers;

class AppServiceProvider
{
    public const string SOURCE = 'shadow-php';
}
PHP);

            $fqcn = $ns . '\\Providers\\AppServiceProvider';
            $shadowAutoload = $shadowDir . '/' . ShadowChecker::CHECK_AUTOLOAD_FILENAME;
            file_put_contents($shadowAutoload, '<?php declare(strict_types=1); spl_autoload_register(static function (string $c): void { if (strtolower($c) === ' . var_export(strtolower($fqcn), true) . ') { require_once ' . var_export($shadowProvider, true) . '; } }, prepend: true);');

            $stalePhp = $projectDir . '/vendor/composer/../../app/Providers/AppServiceProvider.php';
            $bootstrapFile = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../src/bootstrap.php'));

            $vendorVar = var_export($projectDir . '/vendor', true);
            $fqcnVar = var_export($fqcn, true);
            $staleVar = var_export($stalePhp, true);
            $shadowAutoloadVar = var_export($shadowAutoload, true);

            $script = <<<PHP
\$_SERVER['argv'] = ['vendor/phpstan/phpstan/phpstan', 'analyse'];
require_once '{$autoloadFile}';
\\TypePHP\\Lang\\Internal\\Autoload\\TphpAutoloader::unregister();

// Simulate stale Composer optimized classmap + Laravel ErrorException handler
set_error_handler(static function (int \$s, string \$m, string \$f, int \$l): never {
    throw new \\ErrorException(\$m, 0, \$s, \$f, \$l);
});
\$loader = new \\Composer\\Autoload\\ClassLoader({$vendorVar});
\$loader->addClassMap([{$fqcnVar} => {$staleVar}]);
\$loader->register(true);

// Set TPHP_CHECK_AUTOLOAD after ClassLoader::register(true), matching Composer's autoload_files order
putenv('TPHP_CHECK_AUTOLOAD=' . {$shadowAutoloadVar});
\$refCode = str_replace("if (! \\defined('TYPEPHP_LANG_BOOTED'))", 'if (true)', (string) file_get_contents('{$bootstrapFile}'));
\$refCode = str_replace("\\define('TYPEPHP_LANG_BOOTED', true);", '', \$refCode);
eval(preg_replace('/^<\\?php\\b/', '', \$refCode) ?? \$refCode);

echo json_encode([
    'source' => ({$fqcnVar})::SOURCE,
    'file' => str_replace('\\\\', '/', (string) (new \\ReflectionClass({$fqcnVar}))->getFileName()),
    'jit_registered' => \\TypePHP\\Lang\\Internal\\Autoload\\TphpAutoloader::isRegistered(),
]);
PHP;

            $env = getenv();
            if (! \is_array($env)) {
                $env = [];
            }
            $env['TPHP_NO_SHIM'] = '1';

            $proc = proc_open([\PHP_BINARY, '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            expect($proc)->not()->toBeFalse();
            if (\is_resource($proc)) {
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                $stderr = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = proc_close($proc);

                expect($exit)->toBe(0, $stderr . "\n" . $stdout);
                expect(json_decode($stdout, true))->toBe([
                    'source' => 'shadow-php',
                    'file' => $shadowProvider,
                    'jit_registered' => false,
                ]);
            }
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('3. live `tphp check` boots a renamed .tphp provider inside PHPStan bootstrapFiles without crashing', function () {
        $repoRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/../..'));
        if (! is_file($repoRoot . '/vendor/phpstan/phpstan/phpstan')) {
            $this->markTestSkipped('phpstan not installed in vendor/');
        }

        $tmpDir = shadowAutoloadTempDir('tphp-chk-live-boot');
        $shadowDir = shadowAutoloadTempDir('tphp-chk-live-boot-shadow');

        try {
            mkdir($tmpDir . '/app/Providers', 0777, true);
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

            file_put_contents($tmpDir . '/app/Providers/AppServiceProvider.tphp', <<<'TPHP'
<?php

namespace LiveBootDemo\Providers;

class AppServiceProvider
{
    public static function boot(positive-int $n): positive-int
    {
        return $n;
    }
}
TPHP);

            file_put_contents($tmpDir . '/phpstan-boot.php', <<<'PHP'
<?php

declare(strict_types=1);

if (! class_exists(\LiveBootDemo\Providers\AppServiceProvider::class)) {
    throw new \RuntimeException('AppServiceProvider was not autoloaded from shadow workspace');
}

\LiveBootDemo\Providers\AppServiceProvider::boot(1);
PHP);

            file_put_contents($tmpDir . '/phpstan.neon', <<<'NEON'
parameters:
    level: max
    bootstrapFiles:
        - phpstan-boot.php
    paths:
        - app
NEON);

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');

            $exitCode = (new TypePHP\Lang\Internal\Cli\CheckCommand($tmpDir))->execute([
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

            expect($exitCode)->toBe(0, (string) json_encode($payload))
                ->and($payload['ok'])->toBeTrue()
                ->and($payload['diagnostics'])->toBe([])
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
