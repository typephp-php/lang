<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Lang;
use TypePHP\TypePHP;

function fmtTestCreateDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-fmt-cli-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function fmtTestRemoveDir(string $dir): void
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

describe('CLI `tphp fmt` Command', function () {
    afterEach(function () {
        Lang::reset();
        TypePHP::resetConfig();
        Lang::boot();
    });

    test('formats configured project .tphp files, supports --check/--dry-run without modifying disk, and skips unchanged file writes', function () {
        $tmpDir = fmtTestCreateDir();

        try {
            mkdir($tmpDir . '/src', 0777, true);
            mkdir($tmpDir . '/vendor/pkg', 0777, true);

            $dirtyFile = $tmpDir . '/src/Box.tphp';
            $cleanFile = $tmpDir . '/src/Clean.tphp';
            $vendorFile = $tmpDir . '/vendor/pkg/Lib.tphp';

            $dirtySource = "<?php\nclass Box<T>{\npublic function get():T{return \$this->v;}\n}\n";
            $cleanSource = "<?php\n\n\$x = 1;\n";
            $vendorSource = "<?php\n\$v=1;\n";

            file_put_contents($dirtyFile, $dirtySource);
            file_put_contents($cleanFile, $cleanSource);
            file_put_contents($vendorFile, $vendorSource);

            $oldTime = time() - 120;
            touch($cleanFile, $oldTime);
            clearstatcache(true, $cleanFile);
            $cleanMtimeBefore = filemtime($cleanFile);

            Config::setProjectRoot($tmpDir);
            Lang::setConfig([
                'paths' => ['src/**'],
                'exclude' => ['vendor/**'],
            ]);

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            // 1. `--check` fails with exit code 1 and leaves dirty file untouched
            $checkCode = CommandRunner::run(['fmt', '--check'], $out, $err);
            rewind($out);
            $checkOut = (string) stream_get_contents($out);

            expect($checkCode)->toBe(1)
                ->and($checkOut)->toContain('Box.tphp')
                ->and((string) file_get_contents($dirtyFile))->toBe($dirtySource)
                ->and((string) file_get_contents($vendorFile))->toBe($vendorSource)
            ;

            // 2. `fmt` formats dirty file, leaves vendor untouched, and does not rewrite clean file (mtime unchanged)
            $out2 = fopen('php://memory', 'r+');
            $err2 = fopen('php://memory', 'r+');
            /** @var resource $out2 */
            /** @var resource $err2 */

            $fmtCode = CommandRunner::run(['fmt'], $out2, $err2);
            clearstatcache(true, $cleanFile);
            $cleanMtimeAfter = filemtime($cleanFile);

            expect($fmtCode)->toBe(0)
                ->and((string) file_get_contents($dirtyFile))->toBe("<?php\n\nclass Box<T>\n{\n    public function get(): T\n    {\n        return \$this->v;\n    }\n}\n")
                ->and($cleanMtimeAfter)->toBe($cleanMtimeBefore)
                ->and((string) file_get_contents($vendorFile))->toBe($vendorSource)
            ;

            // 3. Repeat `--check` now passes with exit code 0
            $out3 = fopen('php://memory', 'r+');
            $err3 = fopen('php://memory', 'r+');
            /** @var resource $out3 */
            /** @var resource $err3 */

            expect(CommandRunner::run(['fmt', '--check'], $out3, $err3))->toBe(0);

            fclose($out);
            fclose($err);
            fclose($out2);
            fclose($err2);
            fclose($out3);
            fclose($err3);
        } finally {
            fmtTestRemoveDir($tmpDir);
        }
    });

    test('supports explicit file/directory targets, --tab-size, --tabs, fail-safe broken files, and error reporting for invalid paths or flags', function () {
        $tmpDir = fmtTestCreateDir();

        try {
            mkdir($tmpDir . '/sub', 0777, true);
            $twoSpaceFile = $tmpDir . '/Two.tphp';
            $tabsFile = $tmpDir . '/sub/Tabs.tphp';
            $brokenFile = $tmpDir . '/Broken.tphp';
            $phpFile = $tmpDir . '/Plain.php';

            file_put_contents($twoSpaceFile, "<?php\nclass Two{\npublic int \$n=1;\n}\n");
            file_put_contents($tabsFile, "<?php\nclass Tabbed{\npublic int \$n=1;\n}\n");
            file_put_contents($brokenFile, "<?php\n\$b = new Box<int\n");
            file_put_contents($phpFile, "<?php\n\$x=1;\n");

            $out = fopen('php://memory', 'r+');
            $err = fopen('php://memory', 'r+');
            /** @var resource $out */
            /** @var resource $err */

            // --tab-size=2 on single file
            expect(CommandRunner::run(['fmt', '--tab-size=2', $twoSpaceFile], $out, $err))->toBe(0)
                ->and((string) file_get_contents($twoSpaceFile))->toContain('  public int $n = 1;')
            ;

            // --tabs on directory
            expect(CommandRunner::run(['fmt', '--tabs', $tmpDir . '/sub'], $out, $err))->toBe(0)
                ->and((string) file_get_contents($tabsFile))->toContain("\tpublic int \$n = 1;")
            ;

            // Broken file is left untouched and returns 0
            expect(CommandRunner::run(['fmt', $brokenFile], $out, $err))->toBe(0)
                ->and((string) file_get_contents($brokenFile))->toBe("<?php\n\$b = new Box<int\n")
            ;

            // Missing path, non-.tphp file, and unknown flag return exit code 1
            expect(CommandRunner::run(['fmt', $tmpDir . '/Missing.tphp'], $out, $err))->toBe(1)
                ->and(CommandRunner::run(['fmt', $phpFile], $out, $err))->toBe(1)
                ->and(CommandRunner::run(['fmt', '--unknown'], $out, $err))->toBe(1)
                ->and(CommandRunner::run(['fmt', '--tab-size=abc', $twoSpaceFile], $out, $err))->toBe(1)
            ;

            // Help output lists `fmt`
            $helpOut = fopen('php://memory', 'r+');
            /** @var resource $helpOut */
            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('fmt');

            fclose($out);
            fclose($err);
            fclose($helpOut);
        } finally {
            fmtTestRemoveDir($tmpDir);
        }
    });
});
