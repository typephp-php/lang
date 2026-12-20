<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function phase4TempDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-build-p4-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function phase4RemoveDir(string $dir): void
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

describe('Build Phase 4: BuildAuditor & CLI Flags', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('audits composer.json autoload.files, unguarded scripts, missing lang.files, copy_php duplicates, out_dir autoload, and typephp include coverage', function () {
        $tmpDir = phase4TempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/App.tphp', "<?php\n\nnamespace P4;\n\nclass App {}\n");
            file_put_contents($tmpDir . '/src/raw.tphp', "<?php\n\nfunction rawFn(): int { return 1; }\n");
            file_put_contents($tmpDir . '/src/plain_file.php', "<?php\n\nfunction plainFn(): int { return 2; }\n");

            file_put_contents($tmpDir . '/typephp.php', <<<'PHP'
<?php

return [
    'include' => ['src/**'],
    'exclude' => ['vendor/**'],
    'lang' => [
        'paths' => ['src/**'],
        'exclude' => ['src/raw.tphp'],
        'out_dir' => 'dist',
        'emit_autoload' => false,
        'copy_php' => true,
        'files' => ['src/missing.tphp', 'src/raw.tphp'],
    ],
];
PHP);

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'require' => [
                    'typephp/typephp' => '^1.0',
                ],
                'autoload' => [
                    'psr-4' => ['P4\\' => 'src/'],
                    'files' => ['src/raw.tphp', 'src/plain_file.php'],
                ],
                'scripts' => [
                    'post-install-cmd' => ['vendor/bin/tphp build --force'],
                    'post-autoload-dump' => ['if [ -x vendor/bin/tphp ]; then vendor/bin/tphp build; fi'],
                ],
            ]));

            Config::setProjectRoot($tmpDir);
            $res = Builder::build();
            $codes = array_column($res['diagnostics'], 'code');

            expect($codes)->toContain('composer_autoload_tphp_file')
                ->and($codes)->toContain('duplicate_copy_php_autoload_file')
                ->and($codes)->toContain('missing_lang_file')
                ->and($codes)->toContain('uncompiled_lang_file')
                ->and($codes)->toContain('out_dir_without_autoload')
                ->and($codes)->toContain('composer_script_tphp')
                ->and($codes)->toContain('typephp_include_missing_out_dir')
            ;

            $scriptDiags = array_values(array_filter(
                $res['diagnostics'],
                static fn (array $d): bool => $d['code'] === 'composer_script_tphp',
            ));
            expect($scriptDiags)->toHaveCount(1)
                ->and($scriptDiags[0]['message'])->toContain('post-install-cmd')
            ;
        } finally {
            phase4RemoveDir($tmpDir);
        }
    });

    test('audits vendor extension side-by-side warning and overwritten unmarked side-by-side .php files', function () {
        $tmpDir = phase4TempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\n\nclass Box<T> {}\n");
            file_put_contents($tmpDir . '/src/Box.php', "<?php\ndeclare(strict_types=1);\nclass Box {}\n");

            $extClass = 'TestPhase4VendorExt_' . bin2hex(random_bytes(4));
            eval(<<<PHP
final class {$extClass} implements \\TypePHP\\Extension\\ExtensionInterface
{
    public function getConfig(): array
    {
        return [
            'lang' => [
                'paths' => ['vendor/acme/pkg/src/**'],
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
        'out_dir' => null,
    ],
];
PHP);

            Config::setProjectRoot($tmpDir);
            $res = Builder::build(force: true);
            $codes = array_column($res['diagnostics'], 'code');

            expect($codes)->toContain('overwritten_unmarked_php')
                ->and($codes)->toContain('vendor_extension_side_by_side')
            ;
        } finally {
            phase4RemoveDir($tmpDir);
        }
    });

    test('BuildCommand supports --strict, --init-bridge, --bridge, --no-autoload, and --copy-php and suppresses out_dir warning when PSR-4 points into dist/', function () {
        $tmpDir = phase4TempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/App.tphp', "<?php\n\nnamespace P4Cli;\n\nclass App {}\n");
            file_put_contents($tmpDir . '/src/Plain.php', "<?php\n\nnamespace P4Cli;\n\nclass Plain {}\n");
            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'psr-4' => ['P4Cli\\' => ['dist/src/', 'src/']],
                    'files' => ['src/legacy.tphp'],
                ],
            ]));

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**'], 'out_dir' => 'dist']);

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            $strictCode = CommandRunner::run(['build', '--strict', '--no-autoload', '--copy-php'], $out, $err);
            rewind($out);
            rewind($err);
            $outText = (string) stream_get_contents($out);
            $errText = (string) stream_get_contents($err);

            expect($strictCode)->toBe(1)
                ->and($outText)->toContain('composer_autoload_tphp_file')
                ->and($outText)->not()->toContain('out_dir_without_autoload')
                ->and($outText)->toContain('Copied:')
                ->and($errText)->toContain('--strict')
                ->and(is_file($tmpDir . '/dist/autoload.php'))->toBeFalse()
                ->and(is_file($tmpDir . '/dist/src/Plain.php'))->toBeTrue()
            ;

            file_put_contents($tmpDir . '/composer.json', (string) json_encode([
                'autoload' => [
                    'psr-4' => ['P4Cli\\' => 'src/'],
                ],
            ]));

            $out2 = fopen('php://memory', 'r+');
            $err2 = fopen('php://memory', 'r+');
            /** @var resource $out2 */
            /** @var resource $err2 */

            $okCode = CommandRunner::run(['build', '--emit-autoload', '--bridge=bootstrap/tphp_autoload.php', '--strict'], $out2, $err2);
            rewind($out2);
            $out2Text = (string) stream_get_contents($out2);

            expect($okCode)->toBe(0)
                ->and(is_file($tmpDir . '/dist/autoload.php'))->toBeTrue()
                ->and(is_file($tmpDir . '/bootstrap/tphp_autoload.php'))->toBeTrue()
                ->and($out2Text)->toContain('Autoload:')
                ->and($out2Text)->toContain('Bridge:')
                ->and($out2Text)->toContain('bootstrap/tphp_autoload.php')
                ->and($out2Text)->toContain('"autoload.files"')
            ;

            $helpOut = fopen('php://memory', 'r+');
            /** @var resource $helpOut */
            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('--strict');

            fclose($out);
            fclose($err);
            fclose($out2);
            fclose($err2);
            fclose($helpOut);
        } finally {
            phase4RemoveDir($tmpDir);
        }
    });
});
