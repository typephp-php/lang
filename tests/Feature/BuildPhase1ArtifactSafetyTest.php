<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function phase1TempDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-build-p1-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function phase1RemoveDir(string $dir): void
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

describe('Build Phase 1: Config Keys, Generated Marker, Orphan Cleanup & copy_php', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('exposes new lang config defaults and normalizes overrides cleanly without letting extensions override them', function () {
        $tmpDir = phase1TempDir();

        try {
            $extClass = 'TestPhase1Ext_' . bin2hex(random_bytes(4));
            eval(<<<PHP
final class {$extClass} implements \\TypePHP\\Extension\\ExtensionInterface
{
    public function getConfig(): array
    {
        return [
            'lang' => [
                'paths' => ['vendor/acme/lib/src/**'],
                'emit_autoload' => false,
                'copy_php' => true,
                'rewrite_requires' => false,
                'files' => ['vendor/acme/lib/src/evil.tphp'],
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
    ],
];
PHP);

            Config::setProjectRoot($tmpDir);

            expect(Config::shouldEmitAutoload())->toBeTrue()
                ->and(Config::shouldCopyPhp())->toBeFalse()
                ->and(Config::shouldRewriteRequires())->toBeTrue()
                ->and(Config::getFiles())->toBe([])
                ->and(Config::getExtensionPaths())->toBe(['vendor/acme/lib/src/**'])
            ;

            Lang::setConfig([
                'emit_autoload' => false,
                'copy_php' => true,
                'rewrite_requires' => false,
                'files' => ['src\\helpers.tphp', 'src/helpers.tphp', '  '],
            ]);

            expect(Config::shouldEmitAutoload())->toBeFalse()
                ->and(Config::shouldCopyPhp())->toBeTrue()
                ->and(Config::shouldRewriteRequires())->toBeFalse()
                ->and(Config::getFiles())->toBe(['src/helpers.tphp'])
            ;
        } finally {
            phase1RemoveDir($tmpDir);
        }
    });

    test('stamps pure-PHP and shebang outputs with inline marker preserving 1-to-1 lines and ignores mixed HTML and prose mentions', function () {
        $pure = "<?php declare(strict_types=1);\n\nnamespace App;\nclass Box {}\n";
        $stamped = Builder::stampGeneratedMarker($pure);

        expect($stamped)->toBe("<?php declare(strict_types=1); /* @tphp-generated */\n\nnamespace App;\nclass Box {}\n")
            ->and(substr_count($stamped, "\n"))->toBe(substr_count($pure, "\n"))
            ->and(Builder::stampGeneratedMarker($stamped))->toBe($stamped)
            ->and(Builder::hasGeneratedMarkerFromSource($stamped))->toBeTrue()
        ;

        $shebang = "#!/usr/bin/env php\n<?php declare(strict_types=1);\necho 1;\n";
        $stampedShebang = Builder::stampGeneratedMarker($shebang);
        expect($stampedShebang)->toBe("#!/usr/bin/env php\n<?php declare(strict_types=1); /* @tphp-generated */\necho 1;\n")
            ->and(substr_count($stampedShebang, "\n"))->toBe(substr_count($shebang, "\n"))
            ->and(Builder::hasGeneratedMarkerFromSource($stampedShebang))->toBeTrue()
        ;

        $unspaced = '<?php declare(strict_types=1);namespace App;class X{}';
        expect(Builder::stampGeneratedMarker($unspaced))
            ->toBe('<?php declare(strict_types=1); /* @tphp-generated */ namespace App;class X{}')
        ;

        $html = "<div>Hello</div>\n<?php echo 1; ?>\n";
        expect(Builder::stampGeneratedMarker($html))->toBe($html)
            ->and(Builder::hasGeneratedMarkerFromSource($html))->toBeFalse()
        ;

        $fakeString = "<?php declare(strict_types=1);\n\$msg = '/* @tphp-generated */';\n";
        expect(Builder::hasGeneratedMarkerFromSource($fakeString))->toBeFalse();

        $fakeLineComment = "<?php declare(strict_types=1); // /* @tphp-generated */\n";
        expect(Builder::hasGeneratedMarkerFromSource($fakeLineComment))->toBeFalse();
    });

    test('cleans orphaned generated side-by-side .php files without touching handwritten .php and tracks unmarked overwrites', function () {
        $tmpDir = phase1TempDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $oldTphp = $tmpDir . '/src/Old.tphp';
            $oldPhp = $tmpDir . '/src/Old.php';
            $keepPhp = $tmpDir . '/src/Handwritten.php';
            $shadowTphp = $tmpDir . '/src/Shadow.tphp';
            $shadowPhp = $tmpDir . '/src/Shadow.php';

            file_put_contents($oldTphp, "<?php\nnamespace App;\nclass Old {}\n");
            file_put_contents($keepPhp, "<?php\ndeclare(strict_types=1);\nnamespace App;\n\$note = '/* @tphp-generated */';\n");
            file_put_contents($shadowTphp, "<?php\nnamespace App;\nclass Shadow<T> {}\n");
            file_put_contents($shadowPhp, "<?php\ndeclare(strict_types=1);\nnamespace App;\nclass Shadow {}\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**'], 'out_dir' => null]);

            $result = Builder::build(force: true);
            expect($result['compiled'])->toBe(2)
                ->and($result['overwritten_unmarked'])->toBe([$shadowPhp])
                ->and(Builder::hasGeneratedMarker($oldPhp))->toBeTrue()
                ->and(Builder::hasGeneratedMarker($shadowPhp))->toBeTrue()
                ->and(Builder::hasGeneratedMarker($keepPhp))->toBeFalse()
            ;

            unlink($oldTphp);

            $removed = Builder::clean();
            expect($removed)->toBe(2)
                ->and(is_file($oldPhp))->toBeFalse()
                ->and(is_file($shadowPhp))->toBeFalse()
                ->and(is_file($keepPhp))->toBeTrue()
            ;
        } finally {
            phase1RemoveDir($tmpDir);
        }
    });

    test('prunes orphaned generated files in isolated out_dir builds and supports opt-in copy_php with .tphp precedence', function () {
        $tmpDir = phase1TempDir();

        try {
            mkdir($tmpDir . '/src/Sub', 0777, true);
            mkdir($tmpDir . '/vendor/acme/lib/src', 0777, true);

            $oldTphp = $tmpDir . '/src/Sub/Old.tphp';
            $appTphp = $tmpDir . '/src/App.tphp';
            $plainPhp = $tmpDir . '/src/Plain.php';
            $dualPhp = $tmpDir . '/src/App.php';
            $vendorPhp = $tmpDir . '/vendor/acme/lib/src/VendorPlain.php';

            file_put_contents($oldTphp, "<?php\nnamespace App\\Sub;\nclass Old {}\n");
            file_put_contents($appTphp, "<?php\nnamespace App;\nclass App<T> {}\n");
            file_put_contents($plainPhp, "<?php\ndeclare(strict_types=1);\nnamespace App;\nclass Plain {}\n");
            file_put_contents($dualPhp, "<?php\ndeclare(strict_types=1);\nnamespace App;\n// handwritten shadow\nclass App {}\n");
            file_put_contents($vendorPhp, "<?php\nclass VendorPlain {}\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'exclude' => ['vendor/**'],
                'out_dir' => 'dist',
                'copy_php' => true,
            ]);

            $first = Builder::build();
            $distOld = $tmpDir . '/dist/src/Sub/Old.php';
            $distApp = $tmpDir . '/dist/src/App.php';
            $distPlain = $tmpDir . '/dist/src/Plain.php';

            expect($first['compiled'])->toBe(2)
                ->and($first['copied'])->toBe(1)
                ->and($first['pruned'])->toBe(0)
                ->and($first['emitted_files'])->toBe([$distApp, $distOld])
                ->and($first['copied_files'])->toBe([$distPlain])
                ->and((string) file_get_contents($distApp))->toContain('/** @template T */ class App')
                ->and((string) file_get_contents($distPlain))->toBe((string) file_get_contents($plainPhp))
                ->and(Builder::hasGeneratedMarker($distPlain))->toBeFalse()
                ->and(is_file($tmpDir . '/dist/src/Plain.php.php'))->toBeFalse()
                ->and(is_file($tmpDir . '/dist/vendor/acme/lib/src/VendorPlain.php'))->toBeFalse()
            ;

            $incremental = Builder::build();
            expect($incremental['compiled'])->toBe(0)
                ->and($incremental['copied'])->toBe(0)
                ->and($incremental['skipped'])->toBe(2)
                ->and($incremental['copied_files'])->toBe([$distPlain])
            ;

            unlink($oldTphp);

            $afterDelete = Builder::build();
            expect($afterDelete['pruned'])->toBe(1)
                ->and(is_file($distOld))->toBeFalse()
                ->and(is_dir($tmpDir . '/dist/src/Sub'))->toBeFalse()
                ->and(is_file($distApp))->toBeTrue()
                ->and(is_file($distPlain))->toBeTrue()
            ;
        } finally {
            phase1RemoveDir($tmpDir);
        }
    });
});
