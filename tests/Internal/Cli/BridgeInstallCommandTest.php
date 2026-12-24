<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Cli\BridgeInstallCommand;
use TypePHP\Lang\Internal\Cli\BridgeRemoveCommand;
use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Cli\ConfigInitCommand;

function bridgeInstallTempDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-bridge-inst-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function bridgeInstallRemoveDir(string $dir): void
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

describe('TDD: `tphp init` Bridge Idempotency & `tphp bridge:install`', function () {
    test('1. `tphp config:init` is idempotent and restores bridge file and/or composer.json registration even when typephp.php already has lang', function () {
        $tmpDir = bridgeInstallTempDir();
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            $composerPath = $tmpDir . '/composer.json';
            $bridgePath = $tmpDir . '/tphp_autoload.php';
            file_put_contents($composerPath, (string) json_encode([
                'autoload' => [
                    'psr-4' => ['App\\' => 'src/'],
                ],
            ], \JSON_PRETTY_PRINT));

            $init = new ConfigInitCommand($tmpDir);
            $remove = new BridgeRemoveCommand($tmpDir);

            expect($init->execute(['init'], $out, $err))->toBe(0)
                ->and(is_file($tmpDir . '/typephp.php'))->toBeTrue()
                ->and(is_file($bridgePath))->toBeTrue()
            ;

            expect($remove->execute(['bridge:remove'], $out, $err))->toBe(0)
                ->and(is_file($bridgePath))->toBeFalse()
            ;
            $decodedAfterRemove = json_decode((string) file_get_contents($composerPath), true);
            expect(isset($decodedAfterRemove['autoload']['files']))->toBeFalse();

            expect($init->execute(['init'], $out, $err))->toBe(0)
                ->and(is_file($bridgePath))->toBeTrue()
            ;
            $decodedRestored = json_decode((string) file_get_contents($composerPath), true);
            expect($decodedRestored['autoload']['files'])->toBe(['tphp_autoload.php']);

            unlink($bridgePath);
            expect($init->execute(['init'], $out, $err))->toBe(0)
                ->and(is_file($bridgePath))->toBeTrue()
            ;
            $decodedOnlyFile = json_decode((string) file_get_contents($composerPath), true);
            expect($decodedOnlyFile['autoload']['files'])->toBe(['tphp_autoload.php']);

            $past = time() - 120;
            touch($bridgePath, $past);
            clearstatcache(true, $bridgePath);
            $mtimeBefore = filemtime($bridgePath);

            AutoloadGenerator::unregisterBridgeFromComposer($tmpDir, $bridgePath);
            expect($init->execute(['init'], $out, $err))->toBe(0);

            clearstatcache(true, $bridgePath);
            $decodedOnlyComposer = json_decode((string) file_get_contents($composerPath), true);
            expect($decodedOnlyComposer['autoload']['files'])->toBe(['tphp_autoload.php'])
                ->and(filemtime($bridgePath))->toBe($mtimeBefore)
            ;

            touch($composerPath, $past);
            clearstatcache(true, $composerPath);
            $composerMtimeBefore = filemtime($composerPath);

            expect($init->execute(['init'], $out, $err))->toBe(0);
            clearstatcache(true, $bridgePath);
            clearstatcache(true, $composerPath);
            expect(filemtime($bridgePath))->toBe($mtimeBefore)
                ->and(filemtime($composerPath))->toBe($composerMtimeBefore)
            ;

            expect($remove->execute(['bridge:remove'], $out, $err))->toBe(0);
            expect($init->execute(['init', '--no-bridge'], $out, $err))->toBe(0)
                ->and(is_file($bridgePath))->toBeFalse()
            ;

            file_put_contents($tmpDir . '/typephp.php', "<?php\nreturn ['lang' => ['out_dir' => 'dist', 'emit_autoload' => false]];\n");
            expect($init->execute(['init'], $out, $err))->toBe(0)
                ->and(is_file($bridgePath))->toBeFalse()
            ;
        } finally {
            fclose($out);
            fclose($err);
            bridgeInstallRemoveDir($tmpDir);
        }
    });

    test('2. `tphp bridge:install` installs default, custom --bridge, --out, and --side-by-side bridges idempotently and appears in help', function () {
        $tmpDir = bridgeInstallTempDir();
        $out1 = fopen('php://memory', 'r+');
        $out2 = fopen('php://memory', 'r+');
        $out3 = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        $helpOut = fopen('php://memory', 'r+');
        /** @var resource $out1 */
        /** @var resource $out2 */
        /** @var resource $out3 */
        /** @var resource $err */
        /** @var resource $helpOut */

        try {
            $composerPath = $tmpDir . '/composer.json';
            file_put_contents($composerPath, (string) json_encode([
                'autoload' => ['psr-4' => ['App\\' => 'src/']],
            ], \JSON_PRETTY_PRINT));
            file_put_contents($tmpDir . '/typephp.php', <<<'PHP'
<?php
return [
    'lang' => [
        'out_dir' => 'build',
        'files' => ['src/helpers.tphp'],
    ],
];
PHP);

            $cmd = new BridgeInstallCommand($tmpDir);
            expect($cmd->execute(['bridge:install'], $out1, $err))->toBe(0);

            $bridgePath = $tmpDir . '/tphp_autoload.php';
            $bridgeSrc = (string) file_get_contents($bridgePath);
            $decoded = json_decode((string) file_get_contents($composerPath), true);

            rewind($out1);
            $text1 = (string) stream_get_contents($out1);

            expect(is_file($bridgePath))->toBeTrue()
                ->and($bridgeSrc)->toContain("'/build/autoload.php'")
                ->and($bridgeSrc)->toContain("'/src/helpers.tphp'")
                ->and($decoded['autoload']['files'])->toBe(['tphp_autoload.php'])
                ->and($text1)->toContain('created')
                ->and($text1)->toContain('composer dump-autoload')
            ;

            $past = time() - 120;
            touch($bridgePath, $past);
            touch($composerPath, $past);
            clearstatcache(true, $bridgePath);
            clearstatcache(true, $composerPath);
            $bMtime = filemtime($bridgePath);
            $cMtime = filemtime($composerPath);

            expect($cmd->execute(['bridge:install'], $out2, $err))->toBe(0);
            rewind($out2);
            $text2 = (string) stream_get_contents($out2);

            clearstatcache(true, $bridgePath);
            clearstatcache(true, $composerPath);
            expect(filemtime($bridgePath))->toBe($bMtime)
                ->and(filemtime($composerPath))->toBe($cMtime)
                ->and($text2)->toContain('unchanged')
                ->and($text2)->toContain('already registered')
            ;

            expect($cmd->execute(['bridge:install', '--bridge=bootstrap/tphp_autoload.php', '--side-by-side'], $out3, $err))->toBe(0);
            $sidePath = $tmpDir . '/bootstrap/tphp_autoload.php';
            expect(is_file($sidePath))->toBeTrue()
                ->and((string) file_get_contents($sidePath))->toContain('side-by-side builds')
            ;

            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('bridge:install');
        } finally {
            fclose($out1);
            fclose($out2);
            fclose($out3);
            fclose($err);
            fclose($helpOut);
            bridgeInstallRemoveDir($tmpDir);
        }
    });

    test('3. `tphp bridge:install` supports --no-composer-update, refuses non-bridge overwrites unless --force, rolls back on invalid composer.json, and validates flags', function () {
        $tmpDir = bridgeInstallTempDir();
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            $composerPath = $tmpDir . '/composer.json';
            $bridgePath = $tmpDir . '/tphp_autoload.php';
            $cmd = new BridgeInstallCommand($tmpDir);

            file_put_contents($composerPath, '{invalid json');
            expect($cmd->execute(['bridge:install'], $out, $err))->toBe(1)
                ->and(is_file($bridgePath))->toBeFalse()
            ;

            file_put_contents($composerPath, (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]]));
            $outNoUp = fopen('php://memory', 'r+');
            /** @var resource $outNoUp */
            expect($cmd->execute(['bridge:install', '--no-composer-update'], $outNoUp, $err))->toBe(0)
                ->and(is_file($bridgePath))->toBeTrue()
            ;
            rewind($outNoUp);
            expect((string) stream_get_contents($outNoUp))->toContain('composer dump-autoload');
            $decodedNoUp = json_decode((string) file_get_contents($composerPath), true);
            expect(isset($decodedNoUp['autoload']['files']))->toBeFalse();
            fclose($outNoUp);

            $customFile = $tmpDir . '/custom.php';
            file_put_contents($customFile, "<?php\nreturn 'keep';\n");
            expect($cmd->execute(['bridge:install', '--bridge=custom.php'], $out, $err))->toBe(1)
                ->and((string) file_get_contents($customFile))->toBe("<?php\nreturn 'keep';\n")
            ;

            expect($cmd->execute(['bridge:install', '--bridge=custom.php', '--force'], $out, $err))->toBe(0)
                ->and(AutoloadGenerator::isManagedBridgeFile($customFile))->toBeTrue()
            ;

            expect($cmd->execute(['bridge:install', '--side-by-side', '--out=dist'], $out, $err))->toBe(1)
                ->and($cmd->execute(['bridge:install', '--bridge'], $out, $err))->toBe(1)
                ->and($cmd->execute(['bridge:install', '--bridge='], $out, $err))->toBe(1)
                ->and($cmd->execute(['bridge:install', '-o'], $out, $err))->toBe(1)
                ->and($cmd->execute(['bridge:install', '--out='], $out, $err))->toBe(1)
                ->and($cmd->execute(['bridge:install', '--unknown'], $out, $err))->toBe(1)
            ;
        } finally {
            fclose($out);
            fclose($err);
            bridgeInstallRemoveDir($tmpDir);
        }
    });
});
