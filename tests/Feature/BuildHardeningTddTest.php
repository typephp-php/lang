<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use TypePHP\Lang\Internal\Build\AotRequireRewriter;
use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function hardeningTempDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-harden-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function hardeningRemoveDir(string $dir): void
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
 * @return array{exit: int, stdout: string, stderr: string}
 */
function hardeningRunPhp(string $code): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open([\PHP_BINARY, '-r', $code], $descriptors, $pipes);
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

describe('TDD: Build & Autoload Hardening Edge Cases', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('1. incremental builds still report require diagnostics and re-rewrite previously uncompiled targets when lang.paths changes', function () {
        $tmpDir = hardeningTempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $appTphp = $tmpDir . '/src/app.tphp';
            $excludedTphp = $tmpDir . '/src/excluded.tphp';
            $distApp = $tmpDir . '/dist/src/app.php';

            file_put_contents($appTphp, "<?php\n\nrequire_once __DIR__ . '/excluded.tphp';\n");
            file_put_contents($excludedTphp, "<?php\n\nfunction exVal(): int { return 1; }\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'exclude' => ['vendor/**', 'src/excluded.tphp'],
                'out_dir' => 'dist',
            ]);

            $first = Builder::build();
            expect(array_column($first['diagnostics'], 'code'))->toContain('uncompiled_tphp_require')
                ->and((string) file_get_contents($distApp))->toContain("'/excluded.tphp'")
            ;

            $second = Builder::build();
            expect(array_column($second['diagnostics'], 'code'))->toContain('uncompiled_tphp_require');

            Lang::setConfig([
                'paths' => ['src/**'],
                'exclude' => ['vendor/**'],
                'out_dir' => 'dist',
            ]);

            $third = Builder::build();
            expect(array_column($third['diagnostics'], 'code'))->not()->toContain('uncompiled_tphp_require')
                ->and((string) file_get_contents($distApp))->toContain("'/excluded.php'")
            ;
        } finally {
            hardeningRemoveDir($tmpDir);
        }
    });

    test('2. copy_php prunes deleted handwritten .php files from out_dir without deleting custom AfterBuildHook artifacts', function () {
        $tmpDir = hardeningTempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $appTphp = $tmpDir . '/src/App.tphp';
            $oldPlain = $tmpDir . '/src/OldPlain.php';
            $distOldPlain = $tmpDir . '/dist/src/OldPlain.php';
            $hookArtifact = $tmpDir . '/dist/hook_artifact.php';

            file_put_contents($appTphp, "<?php\n\nclass App {}\n");
            file_put_contents($oldPlain, "<?php\n\nclass OldPlain {}\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'copy_php' => true,
                'hooks' => [
                    'after_build' => [
                        static function (array $files, ?string $outDir): void {
                            if ($outDir !== null && ! is_file($outDir . '/hook_artifact.php')) {
                                file_put_contents($outDir . '/hook_artifact.php', "<?php\nreturn ['ok' => true];\n");
                            }
                        },
                    ],
                ],
            ]);

            Builder::build();
            expect(is_file($distOldPlain))->toBeTrue()
                ->and(is_file($hookArtifact))->toBeTrue()
            ;

            unlink($oldPlain);

            $afterDelete = Builder::build();
            expect($afterDelete['pruned'])->toBe(1)
                ->and(is_file($distOldPlain))->toBeFalse()
                ->and(is_file($hookArtifact))->toBeTrue()
            ;
        } finally {
            hardeningRemoveDir($tmpDir);
        }
    });

    test('3. BuildAuditor warns when out_dir emit_autoload or side-by-side lang.files lacks a registered bridge in composer.json', function () {
        $tmpDir = hardeningTempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/App.tphp', "<?php\n\nnamespace H3;\n\nclass App {}\n");
            file_put_contents($tmpDir . '/src/helpers.tphp', "<?php\n\nfunction h3(): int { return 1; }\n");
            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'psr-4' => ['H3\\' => 'src/'],
                ],
            ]));

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'emit_autoload' => true,
            ]);

            $unregisteredDist = Builder::build();
            expect(array_column($unregisteredDist['diagnostics'], 'code'))
                ->toContain('autoload_bridge_not_registered')
            ;

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'psr-4' => ['H3\\' => 'src/'],
                    'files' => ['tphp_autoload.php'],
                ],
            ]));

            $registeredDist = Builder::build();
            expect(array_column($registeredDist['diagnostics'], 'code'))
                ->not()->toContain('autoload_bridge_not_registered')
            ;

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'psr-4' => ['H3\\' => 'src/'],
                ],
            ]));

            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => null,
                'files' => ['src/helpers.tphp'],
            ]);

            $unregisteredSide = Builder::build();
            expect(array_column($unregisteredSide['diagnostics'], 'code'))
                ->toContain('lang_files_bridge_not_registered')
            ;
        } finally {
            hardeningRemoveDir($tmpDir);
        }
    });

    test('4. AotRequireRewriter handles DIRECTORY_SEPARATOR, dirname(__FILE__), project-root relative requires, and reports split .tphp literals', function () {
        $php = <<<'PHP'
<?php declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'helpers.tphp';
require_once __DIR__ . \DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'util.tphp';
require_once dirname(__FILE__) . '/helpers.tphp';
require_once \dirname(__FILE__, 2) . '/shared/boot.tphp';
PHP;

        $map = [
            '/proj/src/helpers.tphp' => '/proj/dist/src/helpers.php',
            '/proj/src/sub/util.tphp' => '/proj/dist/src/sub/util.php',
            '/proj/shared/boot.tphp' => '/proj/dist/shared/boot.php',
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

        expect($res['diagnostics'])->toBe([])
            ->and(substr_count($res['code'], "\n"))->toBe(substr_count($php, "\n"))
            ->and($res['code'])->toContain("require_once __DIR__ . DIRECTORY_SEPARATOR . 'helpers.php';")
            ->and($res['code'])->toContain("require_once __DIR__ . \\DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'util.php';")
            ->and($res['code'])->toContain("require_once dirname(__FILE__) . '/helpers.php';")
            ->and($res['code'])->toContain("require_once \\dirname(__FILE__, 2) . '/shared/boot.php';")
        ;

        $rootRel = AotRequireRewriter::rewrite(
            php: "<?php declare(strict_types=1);\nrequire_once 'src/helpers.tphp';\n",
            sourceFile: '/proj/src/app.tphp',
            targetPhp: '/proj/src/app.php',
            compiledSourceMap: ['/proj/src/helpers.tphp' => '/proj/src/helpers.php'],
            projectRoot: '/proj',
            resolvedOutDir: null,
            copyPhp: false,
        );

        expect($rootRel['diagnostics'])->toBe([])
            ->and($rootRel['code'])->toContain("require_once 'src/helpers.php';")
        ;

        $splitExt = AotRequireRewriter::rewrite(
            php: "<?php declare(strict_types=1);\nrequire_once __DIR__ . '/helpers' . '.t' . 'php';\n",
            sourceFile: '/proj/src/app.tphp',
            targetPhp: '/proj/dist/src/app.php',
            compiledSourceMap: $map,
            projectRoot: '/proj',
            resolvedOutDir: '/proj/dist',
            copyPhp: false,
        );

        expect(array_column($splitExt['diagnostics'], 'code'))->toBe(['unrewritable_tphp_require'])
            ->and($splitExt['diagnostics'][0]['severity'])->toBe('error')
        ;
    });

    test('5. AutoloadGenerator fails fast on deleted side-by-side sources, supports plain .php lang.files without copy_php, and warns on duplicate compiled classes', function () {
        $tmpDir = hardeningTempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/App.tphp', "<?php\n\nnamespace H5Dup;\n\nclass Same {}\n");
            file_put_contents($tmpDir . '/src/AppTwo.tphp', "<?php\n\nnamespace H5Dup;\n\nclass Same {}\n");
            file_put_contents($tmpDir . '/src/plain_boot.php', "<?php\n\ndeclare(strict_types=1);\n\nfunction h5PlainBoot(): string { return 'plain-loaded'; }\n");

            $sideBridge = $tmpDir . '/side_bridge.php';
            AutoloadGenerator::writeBridge($sideBridge, $tmpDir, null, ['src/missing_helper.tphp']);

            $missingSide = hardeningRunPhp('require ' . var_export($sideBridge, true) . ';');
            expect($missingSide['exit'])->not()->toBe(0)
                ->and($missingSide['stderr'])->toContain('Run `vendor/bin/tphp build` before uninstalling `typephp/lang`')
            ;

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'copy_php' => false,
                'files' => ['src/plain_boot.php'],
            ]);

            $res = Builder::build();
            $autoloadPath = $tmpDir . '/dist/autoload.php';

            expect(array_column($res['diagnostics'], 'code'))->toContain('duplicate_compiled_class')
                ->and((string) file_get_contents($autoloadPath))->toContain("require_once __DIR__ . '/../src/plain_boot.php';")
            ;

            $plainProc = hardeningRunPhp('require ' . var_export($autoloadPath, true) . '; echo h5PlainBoot();');
            expect($plainProc['exit'])->toBe(0, $plainProc['stderr'])
                ->and($plainProc['stdout'])->toBe('plain-loaded')
            ;
        } finally {
            hardeningRemoveDir($tmpDir);
        }
    });

    test('6. BuildAuditor accepts dist/src/** in typephp.php include without false warning and flags single .tphp files in composer autoload.classmap', function () {
        $tmpDir = hardeningTempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            mkdir($tmpDir . '/legacy', 0777, true);
            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\n\nnamespace H6;\n\nclass Box {}\n");
            file_put_contents($tmpDir . '/legacy/Helper.tphp', "<?php\n\nnamespace H6Legacy;\n\nclass Helper {}\n");

            file_put_contents($tmpDir . '/typephp.php', <<<'PHP'
<?php

return [
    'include' => ['dist/src/**'],
    'exclude' => ['vendor/**'],
    'lang' => [
        'paths' => ['src/**'],
        'out_dir' => 'dist',
    ],
];
PHP);

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'require' => ['typephp/typephp' => '^1.0'],
                'autoload' => [
                    'psr-4' => ['H6\\' => 'src/'],
                    'files' => ['tphp_autoload.php'],
                ],
            ]));

            Config::setProjectRoot($tmpDir);
            $distRes = Builder::build();
            expect(array_column($distRes['diagnostics'], 'code'))
                ->not()->toContain('typephp_include_missing_out_dir')
            ;

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'classmap' => ['legacy/Helper.tphp'],
                ],
            ]));

            Lang::setConfig([
                'paths' => ['legacy/**'],
                'out_dir' => null,
            ]);

            $classmapRes = Builder::build();
            expect(array_column($classmapRes['diagnostics'], 'code'))
                ->toContain('composer_classmap_tphp_file')
            ;
        } finally {
            hardeningRemoveDir($tmpDir);
        }
    });

    test('7. BuildCommand rejects missing or empty values for -o, --out=, --bridge, and --bridge=', function () {
        $tmpDir = hardeningTempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**'], 'out_dir' => null]);

            foreach (
                [
                    ['build', '-o'],
                    ['build', '--out='],
                    ['build', '--bridge'],
                    ['build', '--bridge='],
                ] as $args
            ) {
                $out = fopen('php://memory', 'r+');
                $err = fopen('php://memory', 'r+');
                /** @var resource $out */
                /** @var resource $err */

                $exitCode = CommandRunner::run($args, $out, $err);
                rewind($err);
                $errText = (string) stream_get_contents($err);

                expect($exitCode)->toBe(1, 'Expected failure for: ' . implode(' ', $args))
                    ->and($errText)->not()->toBe('')
                ;

                fclose($out);
                fclose($err);
            }
        } finally {
            hardeningRemoveDir($tmpDir);
        }
    });

    test('8. defaults out_dir to dist and supports --side-by-side override on build and clean while rejecting conflicting --out flags', function () {
        $tmpDir = hardeningTempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $boxTphp = $tmpDir . '/src/Box.tphp';
            $sidePhp = $tmpDir . '/src/Box.php';
            $distPhp = $tmpDir . '/dist/src/Box.php';
            file_put_contents($boxTphp, "<?php\n\nnamespace H8;\n\nclass Box<T> {}\n");

            Config::setProjectRoot($tmpDir);
            expect(Config::getOutDir())->toBe('dist');

            $defaultBuild = Builder::build();
            expect($defaultBuild['out_dir'])->toBe($tmpDir . '/dist')
                ->and(is_file($distPhp))->toBeTrue()
                ->and(is_file($tmpDir . '/dist/autoload.php'))->toBeTrue()
                ->and(is_file($sidePhp))->toBeFalse()
            ;

            expect(Builder::clean())->toBe(2)
                ->and(is_dir($tmpDir . '/dist'))->toBeFalse()
            ;

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            expect(CommandRunner::run(['build', '--side-by-side'], $out, $err))->toBe(0)
                ->and(is_file($sidePhp))->toBeTrue()
                ->and(is_dir($tmpDir . '/dist'))->toBeFalse()
            ;

            expect(CommandRunner::run(['clean', '--side-by-side'], $out, $err))->toBe(0)
                ->and(is_file($sidePhp))->toBeFalse()
            ;

            expect(CommandRunner::run(['build', '--side-by-side', '--out=dist'], $out, $err))->toBe(1)
                ->and(CommandRunner::run(['clean', '--side-by-side', '-o', 'dist'], $out, $err))->toBe(1)
                ->and(CommandRunner::run(['clean', '-o'], $out, $err))->toBe(1)
                ->and(CommandRunner::run(['clean', '--out='], $out, $err))->toBe(1)
            ;

            fclose($out);
            fclose($err);
        } finally {
            hardeningRemoveDir($tmpDir);
        }
    });

    test('9. incremental build recompiles direct and transitive .tphp subclasses and implementors when an ancestor .tphp changes while skipping unrelated files', function () {
        $tmpDir = hardeningTempDir();
        $ns = 'H9Hier_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src', 0777, true);

            $baseFile = $tmpDir . '/src/BaseUser.tphp';
            $midFile = $tmpDir . '/src/User.tphp';
            $leafFile = $tmpDir . '/src/AdminUser.tphp';
            $contractFile = $tmpDir . '/src/HandlerContract.tphp';
            $serviceFile = $tmpDir . '/src/OrderHandler.tphp';
            $unrelatedFile = $tmpDir . '/src/Unrelated.tphp';

            file_put_contents($baseFile, <<<TPHP
<?php

namespace {$ns};

class BaseUser
{
    public int \$score = 0;

    public function compareTo(BaseUser \$other): int
    {
        return \$this->score <=> \$other->score;
    }
}
TPHP);

            file_put_contents($midFile, <<<TPHP
<?php

namespace {$ns};

class User extends BaseUser
{
    public function compareTo(BaseUser \$other): int
    {
        return \$this->score <=> \$other->score;
    }
}
TPHP);

            file_put_contents($leafFile, <<<TPHP
<?php

namespace {$ns};

class AdminUser extends User
{
    public int \$score = 1;

    public function compareTo(BaseUser \$other): int
    {
        return (\$this->score <=> \$other->score) * 2;
    }
}
TPHP);

            file_put_contents($contractFile, <<<TPHP
<?php

namespace {$ns};

interface HandlerContract
{
    public function handle(string \$payload): void;
}
TPHP);

            file_put_contents($serviceFile, <<<TPHP
<?php

namespace {$ns};

class OrderHandler implements HandlerContract
{
    public function handle(string \$payload): void {}
}
TPHP);

            file_put_contents($unrelatedFile, <<<TPHP
<?php

namespace {$ns};

class Unrelated
{
    public positive-int \$id = 1;
}
TPHP);

            $past = time() - 60;
            foreach ([$baseFile, $midFile, $leafFile, $contractFile, $serviceFile, $unrelatedFile] as $f) {
                touch($f, $past);
            }

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
            ]);

            $first = Builder::build();
            expect($first['compiled'])->toBe(6);

            $distLeaf = $tmpDir . '/dist/src/AdminUser.php';
            $distService = $tmpDir . '/dist/src/OrderHandler.php';
            $distUnrelated = $tmpDir . '/dist/src/Unrelated.php';

            expect((string) file_get_contents($distLeaf))
                ->toContain('public int $score = 1;')
                ->toContain('public function compareTo(BaseUser $other): int')
                ->and((string) file_get_contents($distService))
                ->toContain('public function handle(string $payload): void')
            ;

            foreach (glob($tmpDir . '/dist/src/*.php') ?: [] as $distPhp) {
                touch($distPhp, $past);
            }
            clearstatcache(true, $distUnrelated);
            $unrelatedMtimeBefore = filemtime($distUnrelated);

            file_put_contents($baseFile, <<<TPHP
<?php

namespace {$ns};

class BaseUser<T>
{
    public T \$score;

    public function compareTo(T \$other): int
    {
        return 0;
    }
}
TPHP);
            file_put_contents($contractFile, <<<TPHP
<?php

namespace {$ns};

interface HandlerContract<T>
{
    public function handle(T \$payload): void;
}
TPHP);

            $newer = time() + 10;
            touch($baseFile, $newer);
            touch($contractFile, $newer);

            $second = Builder::build();

            clearstatcache(true, $distUnrelated);
            expect($second['compiled'])->toBe(5)
                ->and($second['skipped'])->toBe(1)
                ->and(filemtime($distUnrelated))->toBe($unrelatedMtimeBefore)
                ->and((string) file_get_contents($distLeaf))
                ->toContain('/** @var int */ public mixed $score = 1;')
                ->toContain('/** @param BaseUser $other */ public function compareTo(mixed $other): int')
                ->and((string) file_get_contents($distService))
                ->toContain('/** @param string $payload */ public function handle(mixed $payload): void')
            ;

            $third = Builder::build();
            expect($third['compiled'])->toBe(0)
                ->and($third['skipped'])->toBe(6)
            ;

            $autoload = var_export($tmpDir . '/dist/autoload.php', true);
            $proc = hardeningRunPhp(<<<PHP
require {$autoload};
\$admin = new \\{$ns}\\AdminUser();
\$handler = new \\{$ns}\\OrderHandler();
\$handler->handle('ok');
echo \$admin->score . ':' . \$admin->compareTo(\$admin);
PHP);

            expect($proc['exit'])->toBe(0, $proc['stderr'])
                ->and($proc['stdout'])->toBe('1:0')
            ;
        } finally {
            hardeningRemoveDir($tmpDir);
        }
    });

    test('10. incremental build recompiles .tphp subclasses when an external plain .php parent file changes', function () {
        $tmpDir = hardeningTempDir();
        $ns = 'H10PhpParent_' . bin2hex(random_bytes(3));
        $tempLoader = new ClassLoader();

        try {
            mkdir($tmpDir . '/src', 0777, true);

            $phpParent = $tmpDir . '/src/LegacyBase.php';
            $tphpChild = $tmpDir . '/src/TypedChild.tphp';

            file_put_contents($phpParent, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class LegacyBase
{
    public int \$val = 0;
}
PHP);

            file_put_contents($tphpChild, <<<TPHP
<?php

namespace {$ns};

class TypedChild extends LegacyBase
{
    public positive-int \$val = 1;
}
TPHP);

            $past = time() - 60;
            touch($phpParent, $past);
            touch($tphpChild, $past);

            $tempLoader->addPsr4($ns . '\\', $tmpDir . '/src');
            $tempLoader->register();

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
            ]);

            $first = Builder::build();
            $distChild = $tmpDir . '/dist/src/TypedChild.php';

            expect($first['compiled'])->toBe(1)
                ->and((string) file_get_contents($distChild))->toContain('/** @var positive-int */ public int $val = 1;')
            ;

            touch($distChild, $past);

            file_put_contents($phpParent, <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

class LegacyBase
{
    public \$val = 0;
}
PHP);
            touch($phpParent, time() + 10);

            $second = Builder::build();
            expect($second['compiled'])->toBe(1)
                ->and($second['skipped'])->toBe(0)
                ->and((string) file_get_contents($distChild))->toContain('/** @var positive-int */ public $val = 1;')
                ->and((string) file_get_contents($distChild))->not()->toContain('public int $val = 1;')
            ;

            $third = Builder::build();
            expect($third['compiled'])->toBe(0)
                ->and($third['skipped'])->toBe(1)
            ;

            $parentExport = var_export($phpParent, true);
            $autoloadExport = var_export($tmpDir . '/dist/autoload.php', true);
            $proc = hardeningRunPhp(<<<PHP
require {$parentExport};
require {$autoloadExport};
\$child = new \\{$ns}\\TypedChild();
echo \$child->val;
PHP);

            expect($proc['exit'])->toBe(0, $proc['stderr'])
                ->and($proc['stdout'])->toBe('1')
            ;
        } finally {
            $tempLoader->unregister();
            hardeningRemoveDir($tmpDir);
        }
    });
});
