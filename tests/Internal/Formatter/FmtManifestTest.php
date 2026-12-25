<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Formatter\FmtManifest;
use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function fmtManifestTempDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function fmtManifestRemoveDir(string $dir): void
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
        $path = $item->getPathname();
        $useRmdir = \DIRECTORY_SEPARATOR === '\\'
            ? ($item->isDir() || ($item->isLink() && ! is_file($path)))
            : (! $item->isLink() && $item->isDir());

        if ($useRmdir) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}

describe('Formatter Manifest Cache (`FmtManifest` & `tphp fmt`)', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('writes manifest in system temp dir without repo pollution, skips rewriting manifest on unchanged re-runs, and catches dirty files', function () {
        $tmpDir = fmtManifestTempDir('tphp-fmt-manifest');
        $manifestPath = FmtManifest::resolvePath($tmpDir);
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $dirty = $tmpDir . '/src/Dirty.tphp';
            $clean = $tmpDir . '/src/Clean.tphp';

            file_put_contents($dirty, "<?php\n\$a=1;\n");
            file_put_contents($clean, "<?php\n\n\$b = 2;\n");
            $past = time() - 120;
            touch($dirty, $past);
            touch($clean, $past);

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**']]);

            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(1)
                ->and(is_file($manifestPath))->toBeTrue()
                ->and(is_file($tmpDir . '/.tphp-fmt-manifest.json'))->toBeFalse()
            ;

            $afterCheck = json_decode((string) file_get_contents($manifestPath), true);
            expect($afterCheck)->toBeArray()
                ->and($afterCheck['schema_version'] ?? null)->toBe(FmtManifest::SCHEMA_VERSION)
                ->and($afterCheck['transpiler_version'] ?? null)->toBe(Transpiler::CACHE_VERSION)
                ->and(isset($afterCheck['files'][$clean]))->toBeTrue()
                ->and(isset($afterCheck['files'][$dirty]))->toBeFalse()
            ;

            expect(CommandRunner::run(['fmt', '--no-progress'], $out, $err))->toBe(0);

            $afterFmt = json_decode((string) file_get_contents($manifestPath), true);
            expect(isset($afterFmt['files'][$dirty]))->toBeTrue()
                ->and(isset($afterFmt['files'][$clean]))->toBeTrue()
            ;

            touch($manifestPath, $past);
            clearstatcache(true, $manifestPath);
            $manifestMtimeBefore = filemtime($manifestPath);

            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(0);
            clearstatcache(true, $manifestPath);
            expect(filemtime($manifestPath))->toBe($manifestMtimeBefore);
        } finally {
            fclose($out);
            fclose($err);
            FmtManifest::delete($tmpDir);
            fmtManifestRemoveDir($tmpDir);
        }
    });

    test('detects older-mtime git checkouts and same-second edits while avoiding spurious manifest churn on identical touch()', function () {
        $tmpDir = fmtManifestTempDir('tphp-fmt-hash');
        $manifestPath = FmtManifest::resolvePath($tmpDir);
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $file = $tmpDir . '/src/Box.tphp';
            file_put_contents($file, "<?php\n\n\$x = 1;\n");
            $past = time() - 120;
            touch($file, $past);

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**']]);

            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(0);

            // Older mtime (git checkout) with unformatted bytes
            file_put_contents($file, "<?php\n\$x=1;\n");
            touch($file, time() - 3600);
            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(1);

            // Format cleanly and test same-second same-length edit
            $now = time();
            file_put_contents($file, "<?php\n\n\$x = 11;\n");
            touch($file, $now);
            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(0);

            file_put_contents($file, "<?php\n\n\$x=11;\n\n");
            touch($file, $now);
            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(1);

            // Touching an already clean file updates mtime cleanly and stays exit 0
            file_put_contents($file, "<?php\n\n\$x = 11;\n");
            touch($file, time() + 60);
            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(0);
            $afterTouch = json_decode((string) file_get_contents($manifestPath), true);
            clearstatcache(true, $file);
            expect($afterTouch['files'][$file]['mtime'] ?? null)->toBe(filemtime($file));
        } finally {
            fclose($out);
            fclose($err);
            FmtManifest::delete($tmpDir);
            fmtManifestRemoveDir($tmpDir);
        }
    });

    test('invalidates on options hash, PHP version (auto mode), transpiler_version bump, and corrupt JSON, and honors --no-cache', function () {
        $tmpDir = fmtManifestTempDir('tphp-fmt-inval');
        $manifestPath = FmtManifest::resolvePath($tmpDir);
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            $autoOpts = new FormatOptions(newWithoutParentheses: 'auto');
            expect($autoOpts->cacheHash(80300))->not()->toBe($autoOpts->cacheHash(80400));

            mkdir($tmpDir . '/src', 0777, true);
            $file = $tmpDir . '/src/Short.tphp';
            file_put_contents($file, "<?php\n\n\$f = fn(int \$x): int => \$x;\n");
            touch($file, time() - 120);

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**']]);

            // --no-cache must not create a manifest file
            expect(CommandRunner::run(['fmt', '--check', '--no-cache', '--no-progress'], $out, $err))->toBe(0)
                ->and(is_file($manifestPath))->toBeFalse()
            ;

            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(0)
                ->and(is_file($manifestPath))->toBeTrue()
            ;

            // Toggling short_closure_space invalidates manifest and flags fn() as needing formatting
            Lang::setConfig([
                'paths' => ['src/**'],
                'fmt' => ['short_closure_space' => true],
            ]);
            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(1);

            // Corrupt JSON and outdated transpiler_version recover transparently
            Lang::setConfig([
                'paths' => ['src/**'],
                'fmt' => ['short_closure_space' => false],
            ]);
            file_put_contents($manifestPath, '{corrupt json');
            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(0);

            $decoded = json_decode((string) file_get_contents($manifestPath), true);
            expect($decoded)->toBeArray();
            $decoded['transpiler_version'] = '0';
            file_put_contents($manifestPath, (string) json_encode($decoded));

            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(0);
            $refreshed = json_decode((string) file_get_contents($manifestPath), true);
            expect($refreshed['transpiler_version'] ?? null)->toBe(Transpiler::CACHE_VERSION);

            $helpOut = fopen('php://memory', 'r+');
            /** @var resource $helpOut */
            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('--no-cache');
            fclose($helpOut);
        } finally {
            fclose($out);
            fclose($err);
            FmtManifest::delete($tmpDir);
            fmtManifestRemoveDir($tmpDir);
        }
    });

    test('preserves cached entries for other files on single-file runs and prunes deleted files on project-wide runs', function () {
        $tmpDir = fmtManifestTempDir('tphp-fmt-prune');
        $manifestPath = FmtManifest::resolvePath($tmpDir);
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            mkdir($tmpDir . '/src', 0777, true);
            $fileA = $tmpDir . '/src/Alpha.tphp';
            $fileB = $tmpDir . '/src/Beta.tphp';

            file_put_contents($fileA, "<?php\n\n\$a = 1;\n");
            file_put_contents($fileB, "<?php\n\n\$b = 2;\n");

            Config::setProjectRoot($tmpDir);
            Lang::setConfig(['paths' => ['src/**']]);

            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(0);

            // Formatting just Alpha must preserve Beta in the manifest
            expect(CommandRunner::run(['fmt', '--check', '--no-progress', $fileA], $out, $err))->toBe(0);
            $afterSingle = json_decode((string) file_get_contents($manifestPath), true);
            expect(isset($afterSingle['files'][$fileA]))->toBeTrue()
                ->and(isset($afterSingle['files'][$fileB]))->toBeTrue()
            ;

            // Deleting Beta and running project-wide fmt prunes Beta from the manifest
            unlink($fileB);
            expect(CommandRunner::run(['fmt', '--check', '--no-progress'], $out, $err))->toBe(0);
            $afterPrune = json_decode((string) file_get_contents($manifestPath), true);
            expect(isset($afterPrune['files'][$fileA]))->toBeTrue()
                ->and(isset($afterPrune['files'][$fileB]))->toBeFalse()
            ;
        } finally {
            fclose($out);
            fclose($err);
            FmtManifest::delete($tmpDir);
            fmtManifestRemoveDir($tmpDir);
        }
    });
});
