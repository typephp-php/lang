<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function createTempBuildDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-build-test-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function removeBuildDirRecursive(string $dir): void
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
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

describe('AOT Build, Clean, CLI Runner & after_build Hooks', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('compiles side-by-side .php files, respects incremental mtime checks and --force, runs after_build hooks, and cleans safely', function () {
        $tmpDir = createTempBuildDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);

            $tphpFile = $tmpDir . '/src/Box.tphp';
            $pairedPhpFile = $tmpDir . '/src/Box.php';
            $handwrittenPhpFile = $tmpDir . '/src/Handwritten.php';

            file_put_contents($tphpFile, "<?php\nnamespace App;\nclass Box<T> { public function __construct(public T \$val) {} }\n");
            file_put_contents($handwrittenPhpFile, "<?php\nnamespace App;\nclass Handwritten {}\n");

            $hookCalls = [];
            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'exclude' => ['vendor/**'],
                'out_dir' => null,
                'hooks' => [
                    'after_build' => [
                        static function (array $files, ?string $outDir) use (&$hookCalls): void {
                            $hookCalls[] = ['files' => $files, 'out_dir' => $outDir];
                        },
                    ],
                ],
            ]);

            $outStream = fopen('php://memory', 'r+');
            $errStream = fopen('php://memory', 'r+');
            expect($outStream)->not()->toBeFalse()
                ->and($errStream)->not()->toBeFalse()
            ;
            /** @var resource $outStream */
            /** @var resource $errStream */

            // 1. Initial build compiles Box.tphp -> Box.php and fires after_build hook
            $exitCode = CommandRunner::run(['build'], $outStream, $errStream);
            expect($exitCode)->toBe(0)
                ->and(is_file($pairedPhpFile))->toBeTrue()
                ->and((string) file_get_contents($pairedPhpFile))->toContain('/** @template T */ class Box')
                ->and($hookCalls)->toHaveCount(1)
                ->and($hookCalls[0]['files'])->toBe([$pairedPhpFile])
                ->and($hookCalls[0]['out_dir'])->toBeNull()
            ;

            // 2. Second build without changes skips compilation (incremental mtime check)
            $secondResult = Builder::build();
            expect($secondResult['compiled'])->toBe(0)
                ->and($secondResult['skipped'])->toBe(1)
                ->and($hookCalls)->toHaveCount(2)
            ;

            // 3. Forced build (`--force`) recompiles even when mtime is unchanged
            $forcedCode = CommandRunner::run(['build', '--force'], $outStream, $errStream);
            expect($forcedCode)->toBe(0)
                ->and($hookCalls)->toHaveCount(3)
            ;

            // 4. Clean removes generated Box.php but leaves Handwritten.php untouched
            $cleanCode = CommandRunner::run(['clean'], $outStream, $errStream);
            expect($cleanCode)->toBe(0)
                ->and(is_file($pairedPhpFile))->toBeFalse()
                ->and(is_file($handwrittenPhpFile))->toBeTrue()
            ;

            fclose($outStream);
            fclose($errStream);
        } finally {
            removeBuildDirRecursive($tmpDir);
        }
    });

    test('supports isolated --out=dir builds and cleans isolated output directories', function () {
        $tmpDir = createTempBuildDir();

        try {
            mkdir($tmpDir . '/src/Models', 0777, true);
            file_put_contents($tmpDir . '/src/Models/User.tphp', "<?php\nnamespace App\\Models;\nclass User { public positive-int \$id; }\n");

            $capturedOutDir = null;
            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'hooks' => [
                    'after_build' => [
                        static function (array $files, ?string $outDir) use (&$capturedOutDir): void {
                            $capturedOutDir = $outDir;
                        },
                    ],
                ],
            ]);

            $outStream = fopen('php://memory', 'r+');
            $errStream = fopen('php://memory', 'r+');
            /** @var resource $outStream */
            /** @var resource $errStream */

            $exitCode = CommandRunner::run(['build', '--out=dist'], $outStream, $errStream);
            $expectedDistFile = $tmpDir . '/dist/src/Models/User.php';

            expect($exitCode)->toBe(0)
                ->and(is_file($expectedDistFile))->toBeTrue()
                ->and($capturedOutDir)->toBe($tmpDir . '/dist')
            ;

            $cleanCode = CommandRunner::run(['clean', '--out=dist'], $outStream, $errStream);
            expect($cleanCode)->toBe(0)
                ->and(is_file($expectedDistFile))->toBeFalse()
            ;

            fclose($outStream);
            fclose($errStream);
        } finally {
            removeBuildDirRecursive($tmpDir);
        }
    });

    test('tphp run executes a .tphp script via JIT and formats .tphp stack traces on TypeError', function () {
        $tmpDir = createTempBuildDir();
        $ns = 'TphpCli_' . bin2hex(random_bytes(3));

        try {
            $scriptFile = $tmpDir . '/playground.tphp';
            file_put_contents($scriptFile, <<<TPHP
<?php

namespace {$ns};

class User {}
class Product {}

class Collection<T>
{
    public function add(T \$item): void {}
}

\$users = new Collection<User>();
\$users->add(new User());
\$users->add(new Product());
TPHP);

            $outStream = fopen('php://memory', 'r+');
            $errStream = fopen('php://memory', 'r+');
            /** @var resource $outStream */
            /** @var resource $errStream */

            $exitCode = CommandRunner::run(['run', $scriptFile], $outStream, $errStream);
            rewind($errStream);
            $errOutput = (string) stream_get_contents($errStream);

            expect($exitCode)->toBe(255)
                ->and($errOutput)->toContain('Fatal error: Uncaught TypePHP\Exception\TypeError:')
                ->and($errOutput)->toContain('playground.tphp on line 15')
                ->and($errOutput)->toContain('playground.tphp(15): ' . $ns . '\\Collection->add(' . $ns . '\\Product)')
            ;

            fclose($outStream);
            fclose($errStream);
        } finally {
            removeBuildDirRecursive($tmpDir);
        }
    });
});
