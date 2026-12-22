<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\AutoloadGenerator;
use TypePHP\Lang\Internal\Cli\BridgeRemoveCommand;
use TypePHP\Lang\Internal\Cli\CommandRunner;

function bridgeRemoveTempDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-bridge-rm-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function bridgeRemoveDirRecursive(string $dir): void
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

describe('AutoloadGenerator::unregisterBridgeFromComposer & `tphp bridge:remove`', function () {
    test('preserves 2-space indent, CRLF, empty JSON objects, unrelated autoload.files entries, and is idempotent', function () {
        $tmpDir = bridgeRemoveTempDir();

        try {
            $composerPath = $tmpDir . '/composer.json';
            $bridgePath = $tmpDir . '/tphp_autoload.php';
            $raw = "{\r\n  \"name\": \"acme/demo\",\r\n  \"require\": {},\r\n  \"extra\": {},\r\n  \"autoload\": {\r\n    \"psr-4\": {\r\n      \"Acme\\\\\": \"src/\"\r\n    },\r\n    \"files\": [\r\n      \"src/helpers.php\",\r\n      \"tphp_autoload.php\",\r\n      \"./tphp_autoload.php\"\r\n    ]\r\n  }\r\n}\r\n";
            file_put_contents($composerPath, $raw);
            file_put_contents($bridgePath, "<?php\n");

            $first = AutoloadGenerator::unregisterBridgeFromComposer($tmpDir, $bridgePath);
            $updated = (string) file_get_contents($composerPath);

            expect($first['status'])->toBe('removed')
                ->and($first['entry'])->toBe('tphp_autoload.php')
                ->and($updated)->toContain("\r\n")
                ->and($updated)->toContain("  \"require\": {},\r\n")
                ->and($updated)->toContain("  \"extra\": {},\r\n")
                ->and($updated)->toContain("    \"files\": [\r\n      \"src/helpers.php\"\r\n    ]\r\n")
                ->and($updated)->not()->toContain('tphp_autoload.php')
            ;

            $pastTime = time() - 120;
            touch($composerPath, $pastTime);
            clearstatcache(true, $composerPath);
            $mtimeBefore = filemtime($composerPath);

            $second = AutoloadGenerator::unregisterBridgeFromComposer($tmpDir, $bridgePath);
            clearstatcache(true, $composerPath);

            expect($second['status'])->toBe('not_registered')
                ->and(filemtime($composerPath))->toBe($mtimeBefore)
            ;
        } finally {
            bridgeRemoveDirRecursive($tmpDir);
        }
    });

    test('drops empty files and autoload keys cleanly when tphp_autoload.php is the only autoload entry', function () {
        $tmpDir = bridgeRemoveTempDir();

        try {
            $composerPath = $tmpDir . '/composer.json';
            $bridgePath = $tmpDir . '/tphp_autoload.php';
            file_put_contents($composerPath, (string) json_encode([
                'name' => 'acme/solo',
                'autoload' => [
                    'files' => ['tphp_autoload.php'],
                ],
            ], \JSON_PRETTY_PRINT));

            $res = AutoloadGenerator::unregisterBridgeFromComposer($tmpDir, $bridgePath);
            $decoded = json_decode((string) file_get_contents($composerPath), true);

            expect($res['status'])->toBe('removed')
                ->and(isset($decoded['autoload']))->toBeFalse()
            ;
        } finally {
            bridgeRemoveDirRecursive($tmpDir);
        }
    });

    test('removes default and custom bridges, prints composer dump-autoload reminder, and is idempotent on re-run', function () {
        $tmpDir = bridgeRemoveTempDir();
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
                'autoload' => [
                    'psr-4' => ['App\\' => 'src/'],
                ],
            ], \JSON_PRETTY_PRINT));

            $bridge = AutoloadGenerator::writeBridge(
                $tmpDir . '/bootstrap/tphp_autoload.php',
                $tmpDir,
                $tmpDir . '/dist',
            );
            AutoloadGenerator::registerBridgeInComposer($tmpDir, $bridge['path']);

            $cmd = new BridgeRemoveCommand($tmpDir);
            expect($cmd->execute(['bridge:remove', '--bridge=bootstrap/tphp_autoload.php'], $out1, $err))->toBe(0)
                ->and(is_file($bridge['path']))->toBeFalse()
            ;

            rewind($out1);
            $text1 = (string) stream_get_contents($out1);
            $decoded = json_decode((string) file_get_contents($composerPath), true);

            expect($text1)->toContain('composer dump-autoload')
                ->and($text1)->toContain('bootstrap/tphp_autoload.php')
                ->and(isset($decoded['autoload']['files']))->toBeFalse()
                ->and($decoded['autoload']['psr-4'])->toBe(['App\\' => 'src/'])
            ;

            expect($cmd->execute(['bridge:remove', '--bridge=bootstrap/tphp_autoload.php'], $out2, $err))->toBe(0);
            rewind($out2);
            expect((string) stream_get_contents($out2))->toContain('No TypePHP bridge file or composer.json entry found');

            expect($cmd->execute(['bridge:remove', '--unknown'], $out3, $err))->toBe(1)
                ->and($cmd->execute(['bridge:remove', '--bridge'], $out3, $err))->toBe(1)
                ->and($cmd->execute(['bridge:remove', '--bridge='], $out3, $err))->toBe(1)
            ;

            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('bridge:remove');
        } finally {
            fclose($out1);
            fclose($out2);
            fclose($out3);
            fclose($err);
            fclose($helpOut);
            bridgeRemoveDirRecursive($tmpDir);
        }
    });

    test('supports --keep-file, --no-composer-update, refuses non-bridge files atomically, and preserves file on invalid composer.json', function () {
        $tmpDir = bridgeRemoveTempDir();
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        /** @var resource $out */
        /** @var resource $err */

        try {
            $composerPath = $tmpDir . '/composer.json';
            $bridge = AutoloadGenerator::writeBridge(
                AutoloadGenerator::defaultBridgePath($tmpDir),
                $tmpDir,
                $tmpDir . '/dist',
            );

            file_put_contents($composerPath, '{invalid json');
            $cmd = new BridgeRemoveCommand($tmpDir);
            expect($cmd->execute(['bridge:remove'], $out, $err))->toBe(1)
                ->and(is_file($bridge['path']))->toBeTrue()
            ;

            file_put_contents($composerPath, (string) json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]]));
            AutoloadGenerator::registerBridgeInComposer($tmpDir, $bridge['path']);

            expect($cmd->execute(['bridge:remove', '--keep-file'], $out, $err))->toBe(0)
                ->and(is_file($bridge['path']))->toBeTrue()
            ;
            $decodedAfterKeep = json_decode((string) file_get_contents($composerPath), true);
            expect(isset($decodedAfterKeep['autoload']['files']))->toBeFalse();

            AutoloadGenerator::registerBridgeInComposer($tmpDir, $bridge['path']);
            $outNoUp = fopen('php://memory', 'r+');
            /** @var resource $outNoUp */
            expect($cmd->execute(['bridge:remove', '--no-composer-update'], $outNoUp, $err))->toBe(0)
                ->and(is_file($bridge['path']))->toBeFalse()
            ;
            rewind($outNoUp);
            expect((string) stream_get_contents($outNoUp))->toContain('composer dump-autoload');
            $decodedAfterNoUp = json_decode((string) file_get_contents($composerPath), true);
            expect($decodedAfterNoUp['autoload']['files'])->toBe(['tphp_autoload.php']);
            fclose($outNoUp);

            $customFile = $tmpDir . '/custom.php';
            file_put_contents($customFile, "<?php\nreturn 'keep me';\n");
            AutoloadGenerator::registerBridgeInComposer($tmpDir, $customFile);

            expect($cmd->execute(['bridge:remove', '--bridge=custom.php'], $out, $err))->toBe(1)
                ->and(is_file($customFile))->toBeTrue()
            ;
            $decodedAfterRefusal = json_decode((string) file_get_contents($composerPath), true);
            expect($decodedAfterRefusal['autoload']['files'])->toBe(['tphp_autoload.php', 'custom.php']);
        } finally {
            fclose($out);
            fclose($err);
            bridgeRemoveDirRecursive($tmpDir);
        }
    });
});
