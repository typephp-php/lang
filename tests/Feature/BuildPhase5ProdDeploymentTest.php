<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function phase5TempDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-build-p5-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function phase5RemoveDir(string $dir): void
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

/**
 * @param array<string, string> $extraEnv
 *
 * @return array{exit: int, stdout: string, stderr: string}
 */
function phase5RunPhp(string $code, array $extraEnv = []): array
{
    $env = getenv();
    if (! \is_array($env)) {
        $env = [];
    }
    foreach ($extraEnv as $k => $v) {
        $env[$k] = $v;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open([\PHP_BINARY, '-r', $code], $descriptors, $pipes, null, $env);
    expect($proc)->not()->toBeFalse();

    if (! \is_resource($proc)) {
        return ['exit' => -1, 'stdout' => '', 'stderr' => 'proc_open failed'];
    }

    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [
        'exit' => proc_close($proc),
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

describe('Build Phase 5: End-to-End Production Deployment Without typephp/lang', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('runs isolated dist/ build without typephp/lang loaded across PSR-4, _external/ extensions, rewritten requires, lang.files, authoritative stub, and native TypeError', function () {
        $projectDir = phase5TempDir();
        $externalDir = phase5TempDir();

        try {
            mkdir($projectDir . '/src', 0777, true);
            mkdir($externalDir . '/src', 0777, true);

            file_put_contents($projectDir . '/src/helpers.tphp', <<<'TPHP'
<?php

namespace P5App;

function helperTag(): non-empty-string
{
    return 'helper-ok';
}
TPHP);

            file_put_contents($projectDir . '/src/Box.tphp', <<<'TPHP'
<?php

namespace P5App;

require_once __DIR__ . '/helpers.tphp';

class Box<T>
{
    public function __construct(public T $value) {}

    public static function acceptInt(positive-int $n): int
    {
        return $n;
    }

    public function summary(): non-empty-string
    {
        return helperTag() . ':' . Handwritten::name() . ':' . \P5Ext\ExtHelper::tag();
    }
}
TPHP);

            file_put_contents($projectDir . '/src/Handwritten.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace P5App;

class Handwritten
{
    public static function name(): string
    {
        return 'plain-ok';
    }
}
PHP);

            file_put_contents($externalDir . '/src/ExtHelper.tphp', <<<'TPHP'
<?php

namespace P5Ext;

class ExtHelper
{
    public static function tag(): non-empty-string
    {
        return 'ext-ok';
    }
}
TPHP);

            $extClass = 'TestPhase5ProdExt_' . bin2hex(random_bytes(4));
            $extDirVar = var_export($externalDir, true);
            eval(<<<PHP
final class {$extClass} implements \\TypePHP\\Extension\\ExtensionInterface
{
    public function getConfig(): array
    {
        return [
            'lang' => [
                'paths' => [{$extDirVar} . '/src/**'],
            ],
        ];
    }
}
PHP);

            file_put_contents($projectDir . '/typephp.php', <<<PHP
<?php

return [
    'extensions' => ['{$extClass}'],
    'lang' => [
        'paths' => ['src/**'],
        'out_dir' => 'dist',
        'files' => ['src/helpers.tphp'],
    ],
];
PHP);

            file_put_contents($projectDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'psr-4' => ['P5App\\' => 'src/'],
                    'files' => ['tphp_autoload.php'],
                ],
            ]));

            Config::setProjectRoot($projectDir);
            $build = Builder::build(force: true);
            $bridge = AutoloadGenerator::writeBridge(
                AutoloadGenerator::defaultBridgePath($projectDir),
                $projectDir,
                $build['out_dir'],
                Config::getFiles(),
            );

            expect($build['compiled'])->toBe(3)
                ->and($build['diagnostics'])->toBe([])
                ->and($build['autoload_file'])->toBe($projectDir . '/dist/autoload.php')
                ->and($bridge['created'])->toBeTrue()
                ->and((string) file_get_contents($projectDir . '/dist/src/Box.php'))->toContain("require_once __DIR__ . '/helpers.php';")
            ;

            $plainFile = var_export($projectDir . '/src/Handwritten.php', true);
            $bridgeFile = var_export($bridge['path'], true);

            $prodCode = <<<PHP
spl_autoload_register(static function (string \$class): void {
    if (\$class === 'P5App\\Handwritten') {
        require_once {$plainFile};
    }
}, prepend: true);

require_once {$bridgeFile};

\$hasLang = class_exists(\\TypePHP\\Lang\\Lang::class, false);
\$box = new \\P5App\\Box(123);
\$nativeRejected = false;
try {
    \\P5App\\Box::acceptInt('not-an-int');
} catch (\\TypeError) {
    \$nativeRejected = true;
}

echo json_encode([
    'has_lang' => \$hasLang,
    'summary' => \$box->summary(),
    'native_rejected' => \$nativeRejected,
]);
PHP;

            $proc = phase5RunPhp($prodCode);
            expect($proc['exit'])->toBe(0, $proc['stderr']);

            $decoded = json_decode($proc['stdout'], true);
            expect($decoded)->toBe([
                'has_lang' => false,
                'summary' => 'helper-ok:plain-ok:ext-ok',
                'native_rejected' => true,
            ]);
        } finally {
            phase5RemoveDir($projectDir);
            phase5RemoveDir($externalDir);
        }
    });

    test('runs self-contained Docker-style dist/ build with copy_php => true after deleting src/ completely', function () {
        $projectDir = phase5TempDir();

        try {
            mkdir($projectDir . '/src', 0777, true);
            file_put_contents($projectDir . '/src/Plain.php', <<<'PHP'
<?php

declare(strict_types=1);

function p5PlainGreet(): string
{
    return 'from-copied-php';
}
PHP);

            file_put_contents($projectDir . '/src/Service.tphp', <<<'TPHP'
<?php

namespace P5Copy;

require_once __DIR__ . '/Plain.php';

class Service
{
    public static function run(): non-empty-string
    {
        return p5PlainGreet();
    }
}
TPHP);

            Config::setProjectRoot($projectDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'copy_php' => true,
            ]);

            $build = Builder::build(force: true);
            $bridge = AutoloadGenerator::writeBridge(
                AutoloadGenerator::defaultBridgePath($projectDir),
                $projectDir,
                $build['out_dir'],
                Config::getFiles(),
            );

            expect($build['compiled'])->toBe(1)
                ->and($build['copied'])->toBe(1)
                ->and($build['diagnostics'])->toBe([])
            ;

            phase5RemoveDir($projectDir . '/src');
            expect(is_dir($projectDir . '/src'))->toBeFalse();

            $proc = phase5RunPhp(
                'require_once ' . var_export($bridge['path'], true) . '; echo \P5Copy\Service::run();',
            );

            expect($proc['exit'])->toBe(0, $proc['stderr'])
                ->and($proc['stdout'])->toBe('from-copied-php')
            ;
        } finally {
            phase5RemoveDir($projectDir);
        }
    });

    test('runs side-by-side build without typephp/lang or .tphp sources present via tphp_autoload.php bridge', function () {
        $projectDir = phase5TempDir();

        try {
            mkdir($projectDir . '/src', 0777, true);
            file_put_contents($projectDir . '/src/helpers.tphp', "<?php\n\nnamespace P5Side;\n\nfunction sideValue(): positive-int { return 5; }\n");
            file_put_contents($projectDir . '/src/Box.tphp', "<?php\n\nnamespace P5Side;\n\nclass Box<T> { public function __construct(public T \$v) {} }\n");

            Config::setProjectRoot($projectDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => null,
                'files' => ['src/helpers.tphp'],
            ]);

            $build = Builder::build(force: true);
            $bridge = AutoloadGenerator::writeBridge(
                AutoloadGenerator::defaultBridgePath($projectDir),
                $projectDir,
                null,
                Config::getFiles(),
            );

            expect($build['compiled'])->toBe(2)
                ->and($build['autoload_file'])->toBeNull()
            ;

            unlink($projectDir . '/src/helpers.tphp');
            unlink($projectDir . '/src/Box.tphp');

            $srcDir = var_export($projectDir . '/src/', true);
            $bridgeFile = var_export($bridge['path'], true);

            $proc = phase5RunPhp(<<<PHP
spl_autoload_register(static function (string \$class): void {
    if (str_starts_with(\$class, 'P5Side\\\\')) {
        \$file = {$srcDir} . substr(\$class, 7) . '.php';
        if (is_file(\$file)) {
            require_once \$file;
        }
    }
});

require_once {$bridgeFile};
echo \P5Side\sideValue() . ':' . (new \P5Side\Box('ok'))->v;
PHP);

            expect($proc['exit'])->toBe(0, $proc['stderr'])
                ->and($proc['stdout'])->toBe('5:ok')
            ;
        } finally {
            phase5RemoveDir($projectDir);
        }
    });

    test('fails clearly on forgotten build without typephp/lang, skips safely in static-analysis skip mode, and honors TPHP_USE_DIST=1', function () {
        $projectDir = phase5TempDir();

        try {
            mkdir($projectDir . '/src', 0777, true);
            file_put_contents($projectDir . '/src/helpers.tphp', "<?php\n\nnamespace P5Modes;\n\nfunction modeVal(): positive-int { return 7; }\n");
            file_put_contents($projectDir . '/src/Box.tphp', "<?php\n\nnamespace P5Modes;\n\nclass Box { public static function label(): string { return 'dist-ok'; } }\n");

            $distBridge = $projectDir . '/tphp_autoload.php';
            AutoloadGenerator::writeBridge(
                $distBridge,
                $projectDir,
                $projectDir . '/dist',
                ['src/helpers.tphp'],
            );

            $forgottenDist = phase5RunPhp('require ' . var_export($distBridge, true) . ';');
            expect($forgottenDist['exit'])->not()->toBe(0)
                ->and($forgottenDist['stderr'])->toContain('Run `vendor/bin/tphp build` before uninstalling `typephp/lang`')
            ;

            $skipMissing = phase5RunPhp(
                'namespace TypePHP\\Lang { final class Lang {} } namespace { require ' . var_export($distBridge, true) . '; echo "skipped"; }',
            );
            expect($skipMissing['exit'])->toBe(0, $skipMissing['stderr'])
                ->and($skipMissing['stdout'])->toBe('skipped')
            ;

            Config::setProjectRoot($projectDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'files' => ['src/helpers.tphp'],
            ]);
            Builder::build(force: true);

            $skipWithDist = phase5RunPhp(
                'namespace TypePHP\\Lang { final class Lang {} } namespace { require ' . var_export($distBridge, true) . '; echo \P5Modes\Box::label() . ":" . \P5Modes\modeVal(); }',
            );
            expect($skipWithDist['exit'])->toBe(0, $skipWithDist['stderr'])
                ->and($skipWithDist['stdout'])->toBe('dist-ok:7')
            ;

            $useDist = phase5RunPhp(
                'namespace TypePHP\\Lang { final class Lang {} } '
                . 'namespace TypePHP\\Lang\\Internal\\Autoload { final class TphpAutoloader { public static function isRegistered(): bool { return true; } } } '
                . 'namespace { require ' . var_export($distBridge, true) . '; echo \P5Modes\Box::label() . ":" . \P5Modes\modeVal(); }',
                ['TPHP_USE_DIST' => '1'],
            );
            expect($useDist['exit'])->toBe(0, $useDist['stderr'])
                ->and($useDist['stdout'])->toBe('dist-ok:7')
            ;

            $sideBridge = $projectDir . '/side_autoload.php';
            AutoloadGenerator::writeBridge(
                $sideBridge,
                $projectDir,
                null,
                ['src/helpers.tphp'],
            );

            $forgottenSide = phase5RunPhp('require ' . var_export($sideBridge, true) . ';');
            expect($forgottenSide['exit'])->not()->toBe(0)
                ->and($forgottenSide['stderr'])->toContain('Run `vendor/bin/tphp build` before uninstalling `typephp/lang`')
            ;
        } finally {
            phase5RemoveDir($projectDir);
        }
    });
});
