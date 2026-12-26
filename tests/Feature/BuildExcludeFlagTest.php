<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function buildExcludeTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

describe('CLI `tphp build --exclude` Flag', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('excludes multiple globs, bare/trailing-slash dirs, specific files, and copy_php mirrors unconditionally even when listed in lang.paths', function () {
        $tmpDir = buildExcludeTempDir('tphp-build-exclude');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            mkdir($tmpDir . '/app/Debug', 0777, true);
            mkdir($tmpDir . '/database/factories', 0777, true);
            mkdir($tmpDir . '/database/seeders', 0777, true);
            mkdir($tmpDir . '/tests/Feature', 0777, true);

            file_put_contents($tmpDir . '/app/User.tphp', "<?php\n\nnamespace App;\n\nclass User {}\n");
            file_put_contents($tmpDir . '/app/Debug/Scratch.tphp', "<?php\n\nnamespace App\\Debug;\n\nclass Scratch {}\n");
            file_put_contents($tmpDir . '/database/factories/UserFactory.tphp', "<?php\n\nnamespace Database\\Factories;\n\nclass UserFactory {}\n");
            file_put_contents($tmpDir . '/database/seeders/DemoSeeder.tphp', "<?php\n\nnamespace Database\\Seeders;\n\nclass DemoSeeder {}\n");
            file_put_contents($tmpDir . '/tests/Feature/UserTest.tphp', "<?php\n\nclass UserTest {}\n");
            file_put_contents($tmpDir . '/tests/PlainHelper.php', "<?php\n\ndeclare(strict_types=1);\n\nfunction testHelper(): int { return 1; }\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['app/**', 'database/**', 'tests/**'],
                'out_dir' => 'dist',
                'copy_php' => true,
            ]);

            $exitCode = CommandRunner::run([
                'build',
                '--no-progress',
                '--exclude=tests',
                '--exclude',
                'database/seeders/',
                '--exclude=app/Debug/Scratch.tphp',
                '--exclude=**/*Factory.tphp',
            ], $out, $err);

            expect($exitCode)->toBe(0)
                ->and(is_file($tmpDir . '/dist/app/User.php'))->toBeTrue()
                ->and(is_file($tmpDir . '/dist/app/Debug/Scratch.php'))->toBeFalse()
                ->and(is_file($tmpDir . '/dist/database/factories/UserFactory.php'))->toBeFalse()
                ->and(is_file($tmpDir . '/dist/database/seeders/DemoSeeder.php'))->toBeFalse()
                ->and(is_file($tmpDir . '/dist/tests/Feature/UserTest.php'))->toBeFalse()
                ->and(is_file($tmpDir . '/dist/tests/PlainHelper.php'))->toBeFalse()
            ;

            $autoload = (string) file_get_contents($tmpDir . '/dist/autoload.php');
            expect($autoload)->toContain('App\\\\User')
                ->and($autoload)->not()->toContain('UserTest')
                ->and($autoload)->not()->toContain('Scratch')
                ->and($autoload)->not()->toContain('UserFactory')
                ->and($autoload)->not()->toContain('DemoSeeder')
            ;
        } finally {
            fclose($out);
            fclose($err);
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('prunes previously emitted artifacts, flags uncompiled_tphp_require under --strict, and validates empty/missing --exclude values', function () {
        $tmpDir = buildExcludeTempDir('tphp-build-exclude-strict');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        $helpOut = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */
        /** @var resource $helpOut */

        try {
            mkdir($tmpDir . '/app', 0777, true);
            mkdir($tmpDir . '/tests', 0777, true);

            file_put_contents($tmpDir . '/tests/helper.tphp', "<?php\n\nfunction exHelper(): int { return 1; }\n");
            file_put_contents($tmpDir . '/app/Main.tphp', "<?php\n\nrequire_once __DIR__ . '/../tests/helper.tphp';\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['app/**', 'tests/**'],
                'out_dir' => 'dist',
            ]);

            $full = Builder::build();
            expect($full['compiled'])->toBe(2)
                ->and(is_file($tmpDir . '/dist/tests/helper.php'))->toBeTrue()
            ;

            $strictCode = CommandRunner::run([
                'build',
                '--strict',
                '--no-progress',
                '--exclude=tests/**',
            ], $out, $err);
            rewind($out);
            $outText = (string) stream_get_contents($out);

            expect($strictCode)->toBe(1)
                ->and($outText)->toContain('uncompiled_tphp_require')
                ->and(is_file($tmpDir . '/dist/tests/helper.php'))->toBeFalse()
            ;

            expect(CommandRunner::run(['build', '--exclude='], $out, $err))->toBe(1)
                ->and(CommandRunner::run(['build', '--exclude'], $out, $err))->toBe(1)
                ->and(CommandRunner::run(['build', '--exclude', '--strict'], $out, $err))->toBe(1)
            ;

            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('--exclude=glob');
        } finally {
            fclose($out);
            fclose($err);
            fclose($helpOut);
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });

    test('unconditionally excludes matching extension lang.paths even for vendor/**', function () {
        $tmpDir = buildExcludeTempDir('tphp-build-exclude-ext');

        try {
            mkdir($tmpDir . '/app', 0777, true);
            mkdir($tmpDir . '/vendor/acme/lib/src', 0777, true);

            file_put_contents($tmpDir . '/app/App.tphp', "<?php\n\nnamespace App;\n\nclass App {}\n");
            file_put_contents($tmpDir . '/vendor/acme/lib/src/Ext.tphp', "<?php\n\nnamespace Acme;\n\nclass Ext {}\n");

            $extClass = 'TestExcludeExt_' . bin2hex(random_bytes(4));
            eval(<<<PHP
final class {$extClass} implements \\TypePHP\\Extension\\ExtensionInterface
{
    public function getConfig(): array
    {
        return [
            'lang' => [
                'paths' => ['vendor/acme/lib/src/**'],
            ],
        ];
    }
}
PHP);

            file_put_contents($tmpDir . '/typephp.php', <<<PHP
<?php

return [
    'extensions' => ['{$extClass}'],
    'exclude' => ['vendor/**'],
    'lang' => [
        'paths' => ['app/**'],
        'out_dir' => 'dist',
    ],
];
PHP);

            Config::setProjectRoot($tmpDir);

            $withExt = Builder::build();
            expect($withExt['compiled'])->toBe(2)
                ->and(is_file($tmpDir . '/dist/vendor/acme/lib/src/Ext.php'))->toBeTrue()
            ;

            $withoutVendor = Builder::build(extraExclude: ['vendor/**']);
            expect($withoutVendor['compiled'])->toBe(0)
                ->and($withoutVendor['skipped'])->toBe(1)
                ->and($withoutVendor['pruned'])->toBe(1)
                ->and(is_file($tmpDir . '/dist/vendor/acme/lib/src/Ext.php'))->toBeFalse()
            ;
        } finally {
            ShadowWorkspace::deleteDirectorySafe($tmpDir);
        }
    });
});
