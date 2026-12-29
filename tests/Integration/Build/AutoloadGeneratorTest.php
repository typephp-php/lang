<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\BuildAuditor;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Internal\Util\PathUtil;
use TypePHP\Lang\Lang;
use TypePHP\Lang\Tests\Support\TempWorkspace;
use TypePHP\TypePHP;

describe('Build Phase 3: AutoloadGenerator & Root Bridge', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('relativePath computes POSIX, parent, root, and cross-drive fallback paths accurately', function () {
        expect(AutoloadGenerator::relativePath('/proj', '/proj/dist/autoload.php'))->toBe('dist/autoload.php')
            ->and(AutoloadGenerator::relativePath('/proj/bootstrap', '/proj/dist/autoload.php'))->toBe('../dist/autoload.php')
            ->and(AutoloadGenerator::relativePath('/', '/dist/autoload.php'))->toBe('dist/autoload.php')
            ->and(AutoloadGenerator::relativePath('C:/proj', 'D:/other/autoload.php'))->toBeNull()
        ;
    });

    test('generates idempotent dist/autoload.php indexing multi-class .tphp files, copy_php files, and lang.files without polluting emitted_files', function () {
        $tmpDir = TempWorkspace::create('tphp-build-p3')->root;

        try {
            mkdir($tmpDir . '/src/Models', 0777, true);

            file_put_contents($tmpDir . '/src/Models/Multi.tphp', <<<'TPHP'
<?php

namespace P3Demo\Models;

class Alpha<T> {}
interface Beta {}
enum Gamma: string { case A = 'a'; }
TPHP);
            file_put_contents($tmpDir . '/src/Plain.php', "<?php\n\nnamespace P3Demo;\n\nclass Plain {}\n");
            file_put_contents($tmpDir . '/src/helpers.tphp', "<?php\n\nnamespace P3Demo;\n\nfunction p3Answer(): positive-int { return 42; }\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'copy_php' => true,
                'files' => ['src/helpers.tphp'],
            ]);

            $result = Builder::build();
            $autoloadPath = $tmpDir . '/dist/autoload.php';

            expect($result['compiled'])->toBe(2)
                ->and($result['copied'])->toBe(1)
                ->and($result['autoload_file'])->toBe($autoloadPath)
                ->and($result['emitted_files'])->not()->toContain($autoloadPath)
                ->and(is_file($autoloadPath))->toBeTrue()
                ->and(Builder::hasGeneratedMarker($autoloadPath))->toBeTrue()
            ;

            $autoloadSource = (string) file_get_contents($autoloadPath);
            expect($autoloadSource)->toContain("'P3Demo\\\\Models\\\\Alpha' => __DIR__ . '/src/Models/Multi.php'")
                ->and($autoloadSource)->toContain("'P3Demo\\\\Models\\\\Beta' => __DIR__ . '/src/Models/Multi.php'")
                ->and($autoloadSource)->toContain("'P3Demo\\\\Models\\\\Gamma' => __DIR__ . '/src/Models/Multi.php'")
                ->and($autoloadSource)->toContain("'P3Demo\\\\Plain' => __DIR__ . '/src/Plain.php'")
                ->and($autoloadSource)->toContain("require_once __DIR__ . '/src/helpers.php';")
                ->and($autoloadSource)->toContain('ClassLoader::getRegisteredLoaders()')
                ->and($autoloadSource)->toContain('->addClassMap($__tphpClassMap)')
                ->and($autoloadSource)->toContain('prepend: true')
                ->and($autoloadSource)->not()->toContain('TypePHP\\Lang')
            ;

            $pastTime = time() - 120;
            touch($autoloadPath, $pastTime);
            clearstatcache(true, $autoloadPath);
            $mtimeBefore = filemtime($autoloadPath);

            Builder::build();
            clearstatcache(true, $autoloadPath);
            expect(filemtime($autoloadPath))->toBe($mtimeBefore);

            $disabled = Builder::build(force: true, emitAutoloadOverride: false);
            expect($disabled['autoload_file'])->toBeNull();
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('writes idempotent tphp_autoload.php bridge for isolated and side-by-side modes and runs without typephp/lang loaded', function () {
        $tmpDir = TempWorkspace::create('tphp-build-p3')->root;

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\n\nnamespace P3Prod;\n\nclass Box<T> { public function __construct(public T \$v) {} }\n");
            file_put_contents($tmpDir . '/src/helpers.tphp', "<?php\n\nnamespace P3Prod;\n\nfunction makeBox(int \$n): Box<int> { return new Box<int>(\$n); }\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'files' => ['src/helpers.tphp'],
            ]);

            Builder::build();

            $bridgePath = $tmpDir . '/bootstrap/tphp_autoload.php';
            $firstWrite = AutoloadGenerator::writeBridge(
                $bridgePath,
                $tmpDir,
                $tmpDir . '/dist',
                ['src/helpers.tphp'],
            );
            expect($firstWrite['created'])->toBeTrue()
                ->and($firstWrite['updated'])->toBeFalse()
            ;

            $secondWrite = AutoloadGenerator::writeBridge(
                $bridgePath,
                $tmpDir,
                $tmpDir . '/dist',
                ['src/helpers.tphp'],
            );
            expect($secondWrite['created'])->toBeFalse()
                ->and($secondWrite['updated'])->toBeFalse()
            ;

            $bridgeSource = (string) file_get_contents($bridgePath);
            expect($bridgeSource)->toContain("'/../dist/autoload.php'")
                ->and($bridgeSource)->toContain('TphpAutoloader::isRegistered()')
                ->and($bridgeSource)->toContain("getenv('TPHP_USE_DIST') === '1'")
            ;

            $probe = 'require ' . var_export($bridgePath, true) . '; echo \P3Prod\makeBox(9)->v;';
            $proc = proc_open([\PHP_BINARY, '-r', $probe], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            expect($proc)->not()->toBeFalse();
            if (\is_resource($proc)) {
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                $stderr = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($proc);

                expect($exitCode)->toBe(0, $stderr)
                    ->and($stdout)->toBe('9')
                ;
            }

            $sideBySideBridge = AutoloadGenerator::buildBridgeSource(
                $tmpDir . '/tphp_autoload.php',
                $tmpDir,
                null,
                ['src/helpers.tphp'],
            );
            expect($sideBySideBridge)->toContain("'/src/helpers.tphp'")
                ->and($sideBySideBridge)->toContain("'/src/helpers.php'")
                ->and($sideBySideBridge)->toContain('Missing compiled file for')
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('4. PathUtil::pathsEqual(), AutoloadGenerator, and BuildAuditor compare Windows bridge paths case-insensitively', function () {
        expect(PathUtil::pathsEqual('C:\\App\\TPHP_Autoload.php', 'c:/app/tphp_autoload.php'))->toBeTrue()
            ->and(PathUtil::pathsEqual('C:/App/src/', 'c:/app/src'))->toBeTrue()
            ->and(PathUtil::pathsEqual('C:/App/a.php', 'D:/App/a.php'))->toBeFalse()
        ;

        $winRoot = 'C:/App';
        $tmpDir = TempWorkspace::create('tphp-bug5-win')->root;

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
