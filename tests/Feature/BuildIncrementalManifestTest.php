<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use TypePHP\Lang\Internal\Build\Builder;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function incBuildTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function incBuildRemoveDir(string $dir): void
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

describe('TDD: Manifest-Backed Incremental AOT Build', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('1. emits .tphp-build-manifest.json in out_dir, excludes it from emitted_files/autoload/pruning, and removes it on clean without changing removed count', function () {
        $tmpDir = incBuildTempDir('tphp-inc-manifest');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            file_put_contents($tmpDir . '/src/Box.tphp', "<?php\n\nnamespace IncOne;\n\nclass Box<T> {}\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
            ]);

            $build = Builder::build();
            $manifestPath = $tmpDir . '/dist/.tphp-build-manifest.json';

            expect($build['compiled'])->toBe(1)
                ->and($build['emitted_files'])->toBe([$tmpDir . '/dist/src/Box.php'])
                ->and(is_file($manifestPath))->toBeTrue()
            ;

            $decoded = json_decode((string) file_get_contents($manifestPath), true);
            expect($decoded)->toBeArray()
                ->and($decoded['schema_version'] ?? null)->toBe(1)
                ->and($decoded['transpiler_version'] ?? null)->toBe(Transpiler::CACHE_VERSION)
                ->and(isset($decoded['files'][$tmpDir . '/src/Box.tphp']))->toBeTrue()
            ;

            $second = Builder::build();
            expect($second['compiled'])->toBe(0)
                ->and($second['skipped'])->toBe(1)
                ->and($second['pruned'])->toBe(0)
                ->and(is_file($manifestPath))->toBeTrue()
            ;

            $removed = Builder::clean();
            expect($removed)->toBe(2)
                ->and(is_file($manifestPath))->toBeFalse()
                ->and(is_dir($tmpDir . '/dist'))->toBeFalse()
            ;
        } finally {
            incBuildRemoveDir($tmpDir);
        }
    });

    test('2. invalidates all compiled outputs on transpiler_version bump and recovers gracefully from corrupt manifests', function () {
        $tmpDir = incBuildTempDir('tphp-inc-version');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $boxFile = $tmpDir . '/src/Box.tphp';
            file_put_contents($boxFile, "<?php\n\nnamespace IncTwo;\n\nclass Box<T> {}\n");
            touch($boxFile, time() - 60);

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**'], 'out_dir' => 'dist']);

            $first = Builder::build();
            $manifestPath = $tmpDir . '/dist/.tphp-build-manifest.json';
            expect($first['compiled'])->toBe(1)
                ->and(is_file($manifestPath))->toBeTrue()
            ;

            $manifest = json_decode((string) file_get_contents($manifestPath), true);
            expect($manifest)->toBeArray();
            $manifest['transpiler_version'] = '0';
            file_put_contents($manifestPath, (string) json_encode($manifest));

            $afterBump = Builder::build();
            expect($afterBump['compiled'])->toBe(1)
                ->and($afterBump['skipped'])->toBe(0)
            ;

            $refreshed = json_decode((string) file_get_contents($manifestPath), true);
            expect($refreshed['transpiler_version'] ?? null)->toBe(Transpiler::CACHE_VERSION);

            file_put_contents($manifestPath, '{corrupt json');
            $afterCorrupt = Builder::build();
            expect($afterCorrupt['compiled'])->toBe(1)
                ->and($afterCorrupt['skipped'])->toBe(0)
            ;
        } finally {
            incBuildRemoveDir($tmpDir);
        }
    });

    test('3. uses content hashing to catch older-mtime git checkouts and same-second same-length edits while avoiding spurious subclass cascades on touch', function () {
        $tmpDir = incBuildTempDir('tphp-inc-hash');
        $ns = 'IncThree_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $baseFile = $tmpDir . '/src/Base.tphp';
            $childFile = $tmpDir . '/src/Child.tphp';
            $distChild = $tmpDir . '/dist/src/Child.php';

            file_put_contents($baseFile, "<?php\n\nnamespace {$ns};\n\nclass Base<T>\n{\n    public function accept(T \$x): void {}\n}\n");
            file_put_contents($childFile, "<?php\n\nnamespace {$ns};\n\nclass Child extends Base<int>\n{\n    public function accept(int \$x): void {}\n    public function num(): int { return 1; }\n}\n");

            $past = time() - 120;
            touch($baseFile, $past);
            touch($childFile, $past);

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**'], 'out_dir' => 'dist']);

            $first = Builder::build();
            expect($first['compiled'])->toBe(2);

            // Case A: git checkout restores an older mtime with different content
            file_put_contents($childFile, "<?php\n\nnamespace {$ns};\n\nclass Child extends Base<int>\n{\n    public function accept(int \$x): void {}\n    public function num(): int { return 777; }\n}\n");
            touch($childFile, time() - 3600);

            $afterCheckout = Builder::build();
            expect($afterCheckout['compiled'])->toBe(1)
                ->and($afterCheckout['skipped'])->toBe(1)
                ->and((string) file_get_contents($distChild))->toContain('return 777;')
            ;

            // Case B: same-second edit with the exact same byte length (777 -> 888)
            clearstatcache(true, $childFile);
            $sameSecondMtime = time();
            file_put_contents($childFile, "<?php\n\nnamespace {$ns};\n\nclass Child extends Base<int>\n{\n    public function accept(int \$x): void {}\n    public function num(): int { return 888; }\n}\n");
            touch($childFile, $sameSecondMtime);

            $buildBeforeRacy = Builder::build();
            expect($buildBeforeRacy['compiled'])->toBe(1)
                ->and((string) file_get_contents($distChild))->toContain('return 888;')
            ;

            file_put_contents($childFile, "<?php\n\nnamespace {$ns};\n\nclass Child extends Base<int>\n{\n    public function accept(int \$x): void {}\n    public function num(): int { return 999; }\n}\n");
            touch($childFile, $sameSecondMtime);

            $afterSameSecond = Builder::build();
            expect($afterSameSecond['compiled'])->toBe(1)
                ->and((string) file_get_contents($distChild))->toContain('return 999;')
            ;

            // Case C: touch() on parent with identical bytes must NOT trigger spurious recompile or subclass cascade
            touch($baseFile, time() + 60);
            $afterTouch = Builder::build();
            expect($afterTouch['compiled'])->toBe(0)
                ->and($afterTouch['skipped'])->toBe(2)
            ;
        } finally {
            incBuildRemoveDir($tmpDir);
        }
    });

    test('4. detects tampered output artifacts and rewrite_requires option toggles', function () {
        $tmpDir = incBuildTempDir('tphp-inc-tamper');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $helperFile = $tmpDir . '/src/helpers.tphp';
            $entryFile = $tmpDir . '/src/entry.tphp';
            $distHelper = $tmpDir . '/dist/src/helpers.php';
            $distEntry = $tmpDir . '/dist/src/entry.php';

            file_put_contents($helperFile, "<?php\n\nfunction incHelper(): positive-int { return 1; }\n");
            file_put_contents($entryFile, "<?php\n\nrequire_once __DIR__ . '/helpers.tphp';\n");

            $past = time() - 120;
            touch($helperFile, $past);
            touch($entryFile, $past);

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'rewrite_requires' => true,
            ]);

            $first = Builder::build();
            expect($first['compiled'])->toBe(2)
                ->and((string) file_get_contents($distEntry))->toContain("'/helpers.php'")
            ;

            // Case A: tampered output file with newer mtime must be restored
            file_put_contents($distHelper, "<?php\n// externally tampered\n");
            touch($distHelper, time() + 120);

            $afterTamper = Builder::build();
            expect($afterTamper['compiled'])->toBe(1)
                ->and($afterTamper['skipped'])->toBe(1)
                ->and((string) file_get_contents($distHelper))->toContain('function incHelper(): int')
            ;

            // Case B: toggling rewrite_requires from true -> false must recompile entry.tphp
            $afterToggleOff = Builder::build(rewriteRequiresOverride: false);
            expect($afterToggleOff['compiled'])->toBeGreaterThanOrEqual(1)
                ->and((string) file_get_contents($distEntry))->toContain("'/helpers.tphp'")
            ;
        } finally {
            incBuildRemoveDir($tmpDir);
        }
    });

    test('5. invalidates subclasses when a plain .php ancestor changes even if its mtime moves backward', function () {
        $tmpDir = incBuildTempDir('tphp-inc-ext-parent');
        $ns = 'IncFive_' . bin2hex(random_bytes(3));
        $loader = new ClassLoader();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $phpParent = $tmpDir . '/src/LegacyBase.php';
            $tphpChild = $tmpDir . '/src/TypedChild.tphp';
            $distChild = $tmpDir . '/dist/src/TypedChild.php';

            file_put_contents($phpParent, "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$ns};\n\nclass LegacyBase\n{\n    public int \$val = 0;\n}\n");
            file_put_contents($tphpChild, "<?php\n\nnamespace {$ns};\n\nclass TypedChild extends LegacyBase\n{\n    public positive-int \$val = 1;\n}\n");

            $past = time() - 120;
            touch($phpParent, $past);
            touch($tphpChild, $past);

            $loader->addPsr4($ns . '\\', $tmpDir . '/src');
            $loader->register();

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**'], 'out_dir' => 'dist']);

            $first = Builder::build();
            expect($first['compiled'])->toBe(1)
                ->and((string) file_get_contents($distChild))->toContain('/** @var positive-int */ public int $val = 1;')
            ;

            // Simulate git checkout switching LegacyBase.php to an older timestamp with untyped property
            file_put_contents($phpParent, "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$ns};\n\nclass LegacyBase\n{\n    public \$val = 0;\n}\n");
            touch($phpParent, time() - 3600);

            $second = Builder::build();
            expect($second['compiled'])->toBe(1)
                ->and($second['skipped'])->toBe(0)
                ->and((string) file_get_contents($distChild))->toContain('/** @var positive-int */ public $val = 1;')
                ->and((string) file_get_contents($distChild))->not()->toContain('public int $val = 1;')
            ;
        } finally {
            $loader->unregister();
            incBuildRemoveDir($tmpDir);
        }
    });

    test('6. stores side-by-side manifest in temp dir without repo pollution, supports --no-incremental, and catches older-mtime copy_php changes', function () {
        $tmpDir = incBuildTempDir('tphp-inc-side');

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $boxFile = $tmpDir . '/src/Box.tphp';
            $plainFile = $tmpDir . '/src/Plain.php';

            file_put_contents($boxFile, "<?php\n\nnamespace IncSix;\n\nclass Box { public function v(): int { return 1; } }\n");
            file_put_contents($plainFile, "<?php\n\ndeclare(strict_types=1);\n\nnamespace IncSix;\n\nclass Plain { public static int \$v = 1; }\n");

            $past = time() - 120;
            touch($boxFile, $past);
            touch($plainFile, $past);

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'out_dir' => 'dist',
                'copy_php' => true,
            ]);

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');

            expect(CommandRunner::run(['build', '--no-incremental'], $out, $err))->toBe(0)
                ->and(is_file($tmpDir . '/dist/src/Box.php'))->toBeTrue()
                ->and(is_file($tmpDir . '/dist/.tphp-build-manifest.json'))->toBeFalse()
            ;

            fclose($out);
            fclose($err);

            Builder::build(force: true);
            file_put_contents($plainFile, "<?php\n\ndeclare(strict_types=1);\n\nnamespace IncSix;\n\nclass Plain { public static int \$v = 99; }\n");
            touch($plainFile, time() - 3600);

            $afterPlainCheckout = Builder::build();
            expect($afterPlainCheckout['copied'])->toBe(1)
                ->and((string) file_get_contents($tmpDir . '/dist/src/Plain.php'))->toContain('$v = 99;')
            ;

            $rawTmp = sys_get_temp_dir();
            $realTmp = realpath($rawTmp);
            $normTmp = rtrim(str_replace('\\', '/', $realTmp !== false ? $realTmp : $rawTmp), '/');
            $sideManifest = $normTmp . '/tphp-build-' . substr(sha1($tmpDir), 0, 12) . '.json';

            $sideFirst = Builder::build(sideBySide: true);
            expect($sideFirst['compiled'])->toBe(1)
                ->and(is_file($tmpDir . '/.tphp-build-manifest.json'))->toBeFalse()
                ->and(is_file($tmpDir . '/src/.tphp-build-manifest.json'))->toBeFalse()
                ->and(is_file($sideManifest))->toBeTrue()
            ;

            file_put_contents($boxFile, "<?php\n\nnamespace IncSix;\n\nclass Box { public function v(): int { return 2; } }\n");
            touch($boxFile, time() - 3600);

            $sideSecond = Builder::build(sideBySide: true);
            expect($sideSecond['compiled'])->toBe(1)
                ->and((string) file_get_contents($tmpDir . '/src/Box.php'))->toContain('return 2;')
            ;

            $sideRemoved = Builder::clean(sideBySide: true);
            expect($sideRemoved)->toBe(1)
                ->and(is_file($sideManifest))->toBeFalse()
            ;
        } finally {
            incBuildRemoveDir($tmpDir);
        }
    });
});
