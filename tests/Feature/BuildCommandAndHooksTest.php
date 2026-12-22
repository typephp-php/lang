<?php

declare(strict_types=1);

use TypePHP\Lang\Build\AfterBuildHook;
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
            @touch($tphpFile, time() - 5);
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

            $exitCode = CommandRunner::run(['build'], $outStream, $errStream);
            expect($exitCode)->toBe(0)
                ->and(is_file($pairedPhpFile))->toBeTrue()
                ->and((string) file_get_contents($pairedPhpFile))->toContain('/** @template T */ class Box')
                ->and($hookCalls)->toHaveCount(1)
                ->and($hookCalls[0]['files'])->toBe([$pairedPhpFile])
                ->and($hookCalls[0]['out_dir'])->toBeNull()
            ;

            $secondResult = Builder::build();
            expect($secondResult['compiled'])->toBe(0)
                ->and($secondResult['skipped'])->toBe(1)
                ->and($hookCalls)->toHaveCount(2)
            ;

            $forcedCode = CommandRunner::run(['build', '--force'], $outStream, $errStream);
            expect($forcedCode)->toBe(0)
                ->and($hookCalls)->toHaveCount(3)
            ;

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
        $scriptFile = str_replace('\\', '/', (string) realpath(__DIR__ . '/../Fixtures/Cli/playground.tphp'));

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
            ->and($errOutput)->toContain('playground.tphp(15): Demo\Collection->add(Demo\Product)')
        ;

        fclose($outStream);
        fclose($errStream);
    });

    test('findSourceFiles skips non-existent path prefixes and prunes excluded directories without traversing them', function () {
        $tmpDir = createTempBuildDir();
        $lockedVendor = $tmpDir . '/vendor/locked';

        try {
            mkdir($tmpDir . '/src', 0777, true);
            mkdir($lockedVendor, 0777, true);
            file_put_contents($tmpDir . '/src/App.tphp', "<?php\nnamespace App;\nclass App {}\n");

            $isNonRootUnix = \DIRECTORY_SEPARATOR !== '\\' && (! \function_exists('posix_geteuid') || posix_geteuid() !== 0);
            if ($isNonRootUnix) {
                chmod($lockedVendor, 0000);
            }

            Config::setProjectRoot($tmpDir);

            Lang::setConfig([
                'paths' => ['missing/**'],
                'exclude' => ['vendor/**'],
            ]);
            expect(Builder::findSourceFiles())->toBe([]);

            Lang::setConfig([
                'paths' => ['**/*.tphp'],
                'exclude' => ['vendor/**'],
            ]);
            expect(Builder::findSourceFiles())->toBe([$tmpDir . '/src/App.tphp']);

            Lang::setConfig([
                'paths' => ['src/Ap*.tphp'],
                'exclude' => ['vendor/**'],
            ]);
            expect(Builder::findSourceFiles())->toBe([$tmpDir . '/src/App.tphp']);
        } finally {
            if (is_dir($lockedVendor)) {
                @chmod($lockedVendor, 0777);
            }
            removeBuildDirRecursive($tmpDir);
        }
    });

    test('clean refuses unsafe --out targets pointing at project root, parent dir, vendor, or source dir', function () {
        $tmpDir = createTempBuildDir();
        $projectDir = $tmpDir . '/project';

        try {
            mkdir($projectDir . '/src', 0777, true);
            mkdir($projectDir . '/vendor/pkg', 0777, true);

            $parentPhp = $tmpDir . '/outside.php';
            $rootPhp = $projectDir . '/typephp.php';
            $srcPhp = $projectDir . '/src/Handwritten.php';
            $vendorPhp = $projectDir . '/vendor/pkg/Lib.php';

            file_put_contents($parentPhp, "<?php\n// parent\n");
            file_put_contents($rootPhp, "<?php\nreturn [];\n");
            file_put_contents($srcPhp, "<?php\nclass Handwritten {}\n");
            file_put_contents($vendorPhp, "<?php\nclass Lib {}\n");

            Config::setProjectRoot($projectDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'exclude' => ['vendor/**'],
            ]);

            foreach (['.', './', '..', 'vendor', 'vendor/pkg', 'src'] as $unsafeOut) {
                expect(static fn () => Builder::clean($unsafeOut))
                    ->toThrow(InvalidArgumentException::class, 'Refusing to clean unsafe output directory')
                ;
            }

            $outStream = fopen('php://memory', 'r+');
            $errStream = fopen('php://memory', 'r+');
            /** @var resource $outStream */
            /** @var resource $errStream */

            $exitCode = CommandRunner::run(['clean', '--out=.'], $outStream, $errStream);
            rewind($errStream);
            $errOutput = (string) stream_get_contents($errStream);

            expect($exitCode)->toBe(1)
                ->and($errOutput)->toContain('Refusing to clean unsafe output directory')
                ->and(is_file($parentPhp))->toBeTrue()
                ->and(is_file($rootPhp))->toBeTrue()
                ->and(is_file($srcPhp))->toBeTrue()
                ->and(is_file($vendorPhp))->toBeTrue()
            ;

            fclose($outStream);
            fclose($errStream);
        } finally {
            removeBuildDirRecursive($tmpDir);
        }
    });

    test('tphp run strips leaked TypePHP generic constructor wrapper closures from stack traces', function () {
        $scriptFile = str_replace('\\', '/', (string) realpath(__DIR__ . '/../Fixtures/Cli/generic_ctor_error.tphp'));

        $outStream = fopen('php://memory', 'r+');
        $errStream = fopen('php://memory', 'r+');
        /** @var resource $outStream */
        /** @var resource $errStream */

        $exitCode = CommandRunner::run(['run', $scriptFile], $outStream, $errStream);
        rewind($errStream);
        $errOutput = (string) stream_get_contents($errStream);

        expect($exitCode)->toBe(255)
            ->and($errOutput)->toContain('Fatal error: Uncaught TypePHP\Exception\TypeError:')
            ->and($errOutput)->toContain('generic_ctor_error.tphp on line 10')
            ->and($errOutput)->toContain('#0 ' . $scriptFile . "(10): Demo\\Box->__construct('not_an_int')")
            ->and($errOutput)->toContain('#1 {main}')
            ->and($errOutput)->not()->toContain('{closure}')
        ;

        fclose($outStream);
        fclose($errStream);
    });

    test('supports AfterBuildHook class-string and configured AfterBuildHook instances alongside closures in hooks.after_build', function () {
        $tmpDir = createTempBuildDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $tphpFile = $tmpDir . '/src/Box.tphp';
            file_put_contents($tphpFile, "<?php\nnamespace App;\nclass Box<T> {}\n");

            $classStringHook = new class () implements AfterBuildHook {
                /**
                 * @var list<array{files: list<string>, out_dir: ?string}>
                 */
                public static array $calls = [];

                public function afterBuild(array $emittedFiles, ?string $outDir): void
                {
                    self::$calls[] = ['files' => $emittedFiles, 'out_dir' => $outDir];
                }
            };
            $classStringHook::$calls = [];

            $instanceHook = new class ('custom-tag') implements AfterBuildHook {
                /**
                 * @var list<array{tag: string, files: list<string>, out_dir: ?string}>
                 */
                public array $calls = [];

                public function __construct(
                    private readonly string $tag,
                ) {
                }

                public function afterBuild(array $emittedFiles, ?string $outDir): void
                {
                    $this->calls[] = ['tag' => $this->tag, 'files' => $emittedFiles, 'out_dir' => $outDir];
                }
            };

            $closureCalls = [];

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'hooks' => [
                    'after_build' => [
                        $classStringHook::class,
                        $instanceHook,
                        static function (array $files, ?string $outDir) use (&$closureCalls): void {
                            $closureCalls[] = ['files' => $files, 'out_dir' => $outDir];
                        },
                    ],
                ],
            ]);

            $result = Builder::build();
            $expectedOut = $tmpDir . '/dist/src/Box.php';

            expect($result['compiled'])->toBe(1)
                ->and($classStringHook::$calls)->toBe([['files' => [$expectedOut], 'out_dir' => $tmpDir . '/dist']])
                ->and($instanceHook->calls)->toBe([['tag' => 'custom-tag', 'files' => [$expectedOut], 'out_dir' => $tmpDir . '/dist']])
                ->and($closureCalls)->toBe([['files' => [$expectedOut], 'out_dir' => $tmpDir . '/dist']])
            ;
        } finally {
            removeBuildDirRecursive($tmpDir);
        }
    });

    test('rejects invalid, non-implementing, non-instantiable, or required-arg hooks.after_build entries clearly', function () {
        $tmpDir = createTempBuildDir();

        try {
            Config::setProjectRoot($tmpDir);

            expect(static fn () => Lang::setConfig([
                'hooks' => ['after_build' => ['NonExistent\\HookClass']],
            ]))->toThrow(InvalidArgumentException::class, 'does not exist');

            expect(static fn () => Lang::setConfig([
                'hooks' => ['after_build' => [stdClass::class]],
            ]))->toThrow(InvalidArgumentException::class, 'must implement');

            expect(static fn () => Lang::setConfig([
                'hooks' => ['after_build' => [AfterBuildHook::class]],
            ]))->toThrow(InvalidArgumentException::class, 'is not instantiable');

            $requiresArgHook = new class ('dep') implements AfterBuildHook {
                public function __construct(public string $dep)
                {
                }

                public function afterBuild(array $emittedFiles, ?string $outDir): void
                {
                }
            };

            expect(static fn () => Lang::setConfig([
                'hooks' => ['after_build' => [$requiresArgHook::class]],
            ]))->toThrow(InvalidArgumentException::class, 'constructor requires arguments');

            expect(static fn () => Lang::setConfig([
                'hooks' => ['after_build' => [123]],
            ]))->toThrow(InvalidArgumentException::class, 'Invalid after_build hook');
        } finally {
            removeBuildDirRecursive($tmpDir);
        }
    });

    test('loads transpiler build configuration from the lang section of typephp.php and inherits top-level exclude', function () {
        $tmpDir = createTempBuildDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            mkdir($tmpDir . '/storage', 0777, true);

            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\nnamespace App;\nclass Box<T> {}\n");
            file_put_contents($tmpDir . '/storage/Ignored.tphp', "<?php\nnamespace App;\nclass Ignored {}\n");

            file_put_contents($tmpDir . '/typephp.php', <<<'PHP'
<?php

return [
    'exclude' => ['vendor/**', 'storage/**'],
    'lang' => [
        'paths' => ['src/**', 'storage/**'],
        'out_dir' => 'dist',
    ],
];
PHP);

            Config::setProjectRoot($tmpDir);
            $result = Builder::build();

            expect($result['compiled'])->toBe(1)
                ->and(is_file($tmpDir . '/dist/src/Box.php'))->toBeTrue()
                ->and(is_file($tmpDir . '/dist/storage/Ignored.php'))->toBeFalse()
            ;
        } finally {
            removeBuildDirRecursive($tmpDir);
        }
    });

    test('reuses TypePHP extensions strictly for whitelisting lang.paths while ignoring exclude, out_dir, and hooks', function () {
        $tmpDir = createTempBuildDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            mkdir($tmpDir . '/vendor/acme/lib/src', 0777, true);

            $appFile = $tmpDir . '/src/App.tphp';
            $extFile = $tmpDir . '/vendor/acme/lib/src/Helper.tphp';
            $skippedExtFile = $tmpDir . '/vendor/acme/lib/src/Skipped.tphp';

            file_put_contents($appFile, "<?php\nnamespace App;\nclass App {}\n");
            file_put_contents($extFile, "<?php\nnamespace Acme\\Lib;\nclass Helper<T> {}\n");
            file_put_contents($skippedExtFile, "<?php\nnamespace Acme\\Lib;\nclass Skipped {}\n");

            $extClass = 'TestAcmeLangExt_' . bin2hex(random_bytes(4));
            $tmpDirVar = var_export($tmpDir, true);
            eval(<<<PHP
final class {$extClass} implements \TypePHP\Extension\ExtensionInterface
{
    public function getConfig(): array
    {
        return [
            'include' => [{$tmpDirVar} . '/vendor/acme/lib/src/**'],
            'lang' => [
                'paths' => ['vendor/acme/lib/src/**'],
                'exclude' => ['src/**'],
                'out_dir' => 'evil-dist',
                'hooks' => [
                    'after_build' => [
                        static function (): void {
                            throw new RuntimeException('Extension hook must never run');
                        },
                    ],
                ],
            ],
        ];
    }
}
PHP);

            file_put_contents($tmpDir . '/typephp.php', <<<PHP
<?php

return [
    'extensions' => ['{$extClass}', 'NonExistent\\Ext', stdClass::class],
    'exclude' => ['vendor/**', 'vendor/acme/lib/src/Skipped.tphp'],
    'lang' => [
        'paths' => ['src/**'],
        'out_dir' => null,
    ],
];
PHP);

            Config::setProjectRoot($tmpDir);

            expect(Config::getExtensionPaths())->toBe(['vendor/acme/lib/src/**'])
                ->and(Config::getOutDir())->toBeNull()
                ->and(Config::getExclude())->toBe(['vendor/**', 'vendor/acme/lib/src/Skipped.tphp'])
                ->and(Config::getAfterBuildHooks())->toBe([])
            ;

            expect(Builder::findSourceFiles(includeExtensions: false))->toBe([$appFile]);

            $result = Builder::build();
            expect($result['compiled'])->toBe(2)
                ->and(is_file($tmpDir . '/src/App.php'))->toBeTrue()
                ->and(is_file($tmpDir . '/vendor/acme/lib/src/Helper.php'))->toBeTrue()
                ->and(is_file($tmpDir . '/vendor/acme/lib/src/Skipped.php'))->toBeFalse()
                ->and(is_dir($tmpDir . '/evil-dist'))->toBeFalse()
            ;

            $removed = Builder::clean();
            expect($removed)->toBe(2)
                ->and(is_file($tmpDir . '/src/App.php'))->toBeFalse()
                ->and(is_file($tmpDir . '/vendor/acme/lib/src/Helper.php'))->toBeFalse()
            ;
        } finally {
            removeBuildDirRecursive($tmpDir);
        }
    });

    test('rejects global function strings like trim as after_build hooks while still allowing closures and callable arrays', function () {
        $tmpDir = createTempBuildDir();

        try {
            Config::setProjectRoot($tmpDir);

            expect(static fn () => Lang::setConfig([
                'hooks' => ['after_build' => ['trim']],
            ]))->toThrow(InvalidArgumentException::class, 'does not exist');

            expect(static fn () => Lang::setConfig([
                'hooks' => ['after_build' => ['strlen']],
            ]))->toThrow(InvalidArgumentException::class, 'does not exist');

            $called = [];
            $handler = new class ($called) {
                /**
                 * @param list<string> $called
                 */
                public function __construct(public array &$called)
                {
                }

                /**
                 * @param list<string> $files
                 */
                public function handle(array $files, ?string $outDir): void
                {
                    $this->called[] = 'array:' . ($outDir ?? 'null');
                }
            };

            Lang::setConfig([
                'paths' => ['src/**'],
                'hooks' => [
                    'after_build' => [
                        [$handler, 'handle'],
                        static function (array $files, ?string $outDir) use (&$called): void {
                            $called[] = 'closure:' . ($outDir ?? 'null');
                        },
                    ],
                ],
            ]);

            Builder::build();
            expect($called)->toBe(['array:' . $tmpDir . '/dist', 'closure:' . $tmpDir . '/dist']);
        } finally {
            removeBuildDirRecursive($tmpDir);
        }
    });

    test('preserves directory structure under _external/ for out-of-root symlinked extension packages during isolated out_dir builds', function () {
        $projectDir = createTempBuildDir();
        $externalDir = createTempBuildDir();

        try {
            mkdir($projectDir . '/src', 0777, true);
            mkdir($externalDir . '/src/Models', 0777, true);
            mkdir($externalDir . '/src/Http', 0777, true);

            file_put_contents($projectDir . '/src/App.tphp', "<?php\nnamespace App;\nclass App {}\n");
            file_put_contents($externalDir . '/src/Models/User.tphp', "<?php\nnamespace Acme\\Models;\nclass User {}\n");
            file_put_contents($externalDir . '/src/Http/User.tphp', "<?php\nnamespace Acme\\Http;\nclass User {}\n");

            $extClass = 'TestExternalPathExt_' . bin2hex(random_bytes(4));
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
    ],
];
PHP);

            Config::setProjectRoot($projectDir);

            $result = Builder::build();
            $expectedApp = $projectDir . '/dist/src/App.php';
            $expectedModelsUser = Builder::resolveOutputPath($externalDir . '/src/Models/User.tphp', $projectDir . '/dist', $projectDir);
            $expectedHttpUser = Builder::resolveOutputPath($externalDir . '/src/Http/User.tphp', $projectDir . '/dist', $projectDir);

            expect($result['compiled'])->toBe(3)
                ->and($expectedModelsUser)->not()->toBe($expectedHttpUser)
                ->and($expectedModelsUser)->toContain('/dist/_external/')
                ->and($expectedModelsUser)->toEndWith('/src/Models/User.php')
                ->and($expectedHttpUser)->toEndWith('/src/Http/User.php')
                ->and(is_file($expectedApp))->toBeTrue()
                ->and(is_file($expectedModelsUser))->toBeTrue()
                ->and(is_file($expectedHttpUser))->toBeTrue()
                ->and((string) file_get_contents($expectedModelsUser))->toContain('namespace Acme\\Models;')
                ->and((string) file_get_contents($expectedHttpUser))->toContain('namespace Acme\\Http;')
            ;

            expect(Builder::resolveOutputPath('D:/packages/acme/src/Models/User.tphp', 'C:/app/dist', 'C:/app'))
                ->toBe('C:/app/dist/_external/D/packages/acme/src/Models/User.php')
            ;

            expect(Builder::resolveOutputPath('/a/b/../c/Item.tphp', '/proj/dist', '/proj'))
                ->toBe('/proj/dist/_external/a/c/Item.php')
            ;

            $distAutoload = $projectDir . '/dist/autoload.php';
            expect($result['autoload_file'])->toBe($distAutoload)
                ->and(is_file($distAutoload))->toBeTrue()
            ;

            $removed = Builder::clean();
            expect($removed)->toBe(4)
                ->and(is_file($distAutoload))->toBeFalse()
                ->and(is_file($externalDir . '/src/Models/User.tphp'))->toBeTrue()
                ->and(is_file($externalDir . '/src/Http/User.tphp'))->toBeTrue()
            ;
        } finally {
            removeBuildDirRecursive($projectDir);
            removeBuildDirRecursive($externalDir);
        }
    });

    test('tphp build --no-hooks compiles .tphp files while skipping hooks.after_build', function () {
        $tmpDir = createTempBuildDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\nnamespace App;\nclass Box<T> {}\n");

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

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            expect(CommandRunner::run(['build', '--no-hooks'], $out, $err))->toBe(0)
                ->and(is_file($tmpDir . '/dist/src/Box.php'))->toBeTrue()
                ->and($hookCalls)->toBe(0)
            ;

            fclose($out);
            fclose($err);
        } finally {
            removeBuildDirRecursive($tmpDir);
        }
    });
});
