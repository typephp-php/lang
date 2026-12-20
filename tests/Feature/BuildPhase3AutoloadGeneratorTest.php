<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function phase3TempDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-build-p3-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function phase3RemoveDir(string $dir): void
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
        $tmpDir = phase3TempDir();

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
            phase3RemoveDir($tmpDir);
        }
    });

    test('writes idempotent tphp_autoload.php bridge for isolated and side-by-side modes and runs without typephp/lang loaded', function () {
        $tmpDir = phase3TempDir();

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
            phase3RemoveDir($tmpDir);
        }
    });
});
