<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\AotRequireRewriter;
use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\BuildAuditor;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Check\AnalyzerAdapter;
use TypePHP\Lang\Internal\Check\ShadowChecker;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Util\PathUtil;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function bugFixTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('Bug Fixes: Remap Drift, Builder ComposerProjectIndex, Require Terminators & Windows Path Equality', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('1. ShadowChecker::remapDiagnostics() preserves $symbolMap overrides so line numbers stay exact when parent .tphp is not autoloaded', function () {
        $projectDir = bugFixTempDir('tphp-bug1-proj');
        $shadowDir = bugFixTempDir('tphp-bug1-shadow');
        $ns = 'Bug1Remap_' . bin2hex(random_bytes(3));

        try {
            mkdir($projectDir . '/src', 0777, true);

            file_put_contents($projectDir . '/src/Base.tphp', <<<TPHP
<?php

namespace {$ns};

class Base<T>
{
    public function handle(T \$item): int
    {
        return 0;
    }
}
TPHP);

            $childFile = $projectDir . '/src/Child.tphp';
            $childSource = <<<TPHP
<?php

namespace {$ns};

class Child extends Base<string>
{
    public function handle(string \$item): int
    {
        return 'bad';
    }
}
TPHP;
            file_put_contents($childFile, $childSource);

            $shadowChild = $shadowDir . '/src/Child.php';

            $lineReaderAdapter = new class ($shadowChild) implements AnalyzerAdapter {
                public function __construct(private readonly string $shadowChild)
                {
                }

                public function name(): string
                {
                    return 'linereader';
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
                    return ['src'];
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
                    return [$binary, '-r', 'echo "ok";'];
                }

                public function parseOutput(string $stdout, string $stderr, int $exitCode): array
                {
                    $lines = explode("\n", (string) file_get_contents($this->shadowChild));
                    $genLine = (int) array_search("        return 'bad';", $lines, true) + 1;

                    return [
                        'ok' => true,
                        'diagnostics' => [[
                            'file' => $this->shadowChild,
                            'line' => $genLine,
                            'column' => 0,
                            'severity' => 'error',
                            'code' => 'return.type',
                            'source' => 'linereader',
                            'message' => 'Should return int but returns string.',
                        ]],
                        'error' => null,
                    ];
                }
            };

            $checker = new ShadowChecker([$lineReaderAdapter]);
            $res = $checker->check($projectDir, 'linereader', ['src'], [], $shadowDir);

            expect($res['ok'])->toBeTrue()
                ->and((string) file_get_contents($shadowChild))->toContain('@param string $item')
                ->and($res['diagnostics'])->toHaveCount(1)
                ->and($res['diagnostics'][0]['file'])->toBe('src/Child.tphp')
                ->and($res['diagnostics'][0]['line'])->toBe(9)
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($shadowDir);
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('2. Builder resolves and tracks external plain .php parents via ComposerProjectIndex even without ClassLoader or addPsr4 registered', function () {
        $projectDir = bugFixTempDir('tphp-bug2-proj');
        $ns = 'Bug2Index_' . bin2hex(random_bytes(3));

        try {
            mkdir($projectDir . '/src', 0777, true);
            file_put_contents($projectDir . '/composer.json', (string) json_encode([
                'autoload' => ['psr-4' => [$ns . '\\' => 'src/']],
            ]));

            $parentFile = $projectDir . '/src/LegacyBase.php';
            $childFile = $projectDir . '/src/TypedChild.tphp';
            $distChild = $projectDir . '/dist/src/TypedChild.php';

            file_put_contents($parentFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class LegacyBase
{
    public \$val = 0;
}
PHP);

            file_put_contents($childFile, <<<TPHP
<?php

namespace {$ns};

class TypedChild extends LegacyBase
{
    public positive-int \$val = 1;
}
TPHP);

            $past = time() - 120;
            touch($parentFile, $past);
            touch($childFile, $past);

            Config::setProjectRoot($projectDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
            ]);

            $first = Builder::build();
            expect($first['compiled'])->toBe(1)
                ->and((string) file_get_contents($distChild))->toContain('/** @var positive-int */ public $val = 1;')
                ->and((string) file_get_contents($distChild))->not()->toContain('public int $val = 1;')
            ;

            file_put_contents($parentFile, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class LegacyBase
{
    public int \$val = 0;
}
PHP);
            touch($parentFile, time() - 3600);

            $second = Builder::build();
            expect($second['compiled'])->toBe(1)
                ->and($second['skipped'])->toBe(0)
                ->and((string) file_get_contents($distChild))->toContain('/** @var positive-int */ public int $val = 1;')
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($projectDir);
        }
    });

    test('3. AotRequireRewriter rewrites unparenthesized requires in ternary truthy branches and trailing match arms while leaving Elvis ?: untouched', function () {
        $php = <<<'PHP'
<?php declare(strict_types=1);

$x = $flag ? require __DIR__ . '/a.tphp' : require __DIR__ . '/b.tphp';
$y = match ($mode) {
    'a' => require __DIR__ . '/a.tphp',
    default => require __DIR__ . '/b.tphp'
};
$z = $flag ? require __DIR__ . '/missing.tphp' : null;
$elvis = require __DIR__ . '/a.tphp' ?: 'fallback';
PHP;

        $map = [
            '/proj/src/a.tphp' => '/proj/dist/src/a.php',
            '/proj/src/b.tphp' => '/proj/dist/src/b.php',
        ];

        $res = AotRequireRewriter::rewrite(
            php: $php,
            sourceFile: '/proj/src/app.tphp',
            targetPhp: '/proj/dist/src/app.php',
            compiledSourceMap: $map,
            projectRoot: '/proj',
            resolvedOutDir: '/proj/dist',
            copyPhp: false,
        );

        expect($res['code'])->toContain("\$x = \$flag ? require __DIR__ . '/a.php' : require __DIR__ . '/b.php';")
            ->and($res['code'])->toContain("default => require __DIR__ . '/b.php'\n};")
            ->and($res['code'])->toContain("\$z = \$flag ? require __DIR__ . '/missing.tphp' : null;")
            ->and($res['code'])->toContain("\$elvis = require __DIR__ . '/a.tphp' ?: 'fallback';")
            ->and($res['diagnostics'])->toHaveCount(1)
            ->and($res['diagnostics'][0]['code'])->toBe('uncompiled_tphp_require')
            ->and($res['diagnostics'][0]['line'])->toBe(8)
        ;
    });

    test('4. PathUtil::pathsEqual(), AutoloadGenerator, and BuildAuditor compare Windows bridge paths case-insensitively', function () {
        expect(PathUtil::pathsEqual('C:\\App\\TPHP_Autoload.php', 'c:/app/tphp_autoload.php'))->toBeTrue()
            ->and(PathUtil::pathsEqual('C:/App/src/', 'c:/app/src'))->toBeTrue()
            ->and(PathUtil::pathsEqual('C:/App/a.php', 'D:/App/a.php'))->toBeFalse()
        ;

        $winRoot = 'C:/App';
        $tmpDir = bugFixTempDir('tphp-bug5-win');

        try {
            $composerPath = $tmpDir . '/composer.json';
            file_put_contents($composerPath, (string) json_encode([
                'autoload' => [
                    'files' => ['C:\\App\\TPHP_Autoload.php'],
                ],
            ]));

            // On Windows compare directly; on POSIX verify case-insensitive drive-letter path equality helper
            if (\DIRECTORY_SEPARATOR === '\\') {
                $targetBridge = $tmpDir . '/tphp_autoload.php';
                file_put_contents($composerPath, (string) json_encode([
                    'autoload' => [
                        'files' => [strtoupper(substr($tmpDir, 0, 1)) . substr($tmpDir, 1) . '\\TPHP_Autoload.php'],
                    ],
                ]));

                expect(BuildAuditor::isBridgeRegisteredInComposer($tmpDir, $targetBridge))->toBeTrue()
                    ->and(AutoloadGenerator::registerBridgeInComposer($tmpDir, $targetBridge)['status'])->toBe('already_registered')
                    ->and(AutoloadGenerator::unregisterBridgeFromComposer($tmpDir, $targetBridge)['status'])->toBe('removed')
                ;
            } else {
                expect(PathUtil::pathsEqual($winRoot . '/tphp_autoload.php', 'c:\\app\\TPHP_Autoload.php'))->toBeTrue();
            }
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });
});
