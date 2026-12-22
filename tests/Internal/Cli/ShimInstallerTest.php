<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Cli\CommandRunner;
use TypePHP\Lang\Internal\Cli\ShimInstallCommand;
use TypePHP\Lang\Internal\Cli\ShimInstaller;
use TypePHP\Lang\Internal\Cli\ShimUninstallCommand;

function shimTestCreateDir(): string
{
    $dir = sys_get_temp_dir() . '/tphp-shim-test-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function shimTestRemoveDir(string $dir): void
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

/**
 * @param array<string, string|false> $backup
 */
function shimTestRestoreEnv(array $backup): void
{
    foreach ($backup as $key => $val) {
        if ($val === false) {
            putenv($key);
        } else {
            putenv($key . '=' . $val);
        }
    }
}

describe('ShimInstaller: Idempotency & No Side Effects (TDD)', function () {
    test('install() is idempotent and does not mutate shell rc files or delete vendor/bin/tphp', function () {
        $tmpDir = shimTestCreateDir();
        $fakeHome = $tmpDir . '/home';
        $fakeUserBin = $fakeHome . '/bin';
        $fakeRepo = $tmpDir . '/repo';
        $fakeBin = $fakeRepo . '/bin/tphp';
        $fakeVendorBin = $fakeRepo . '/vendor/bin/tphp';
        $bashrc = $fakeHome . '/.bashrc';
        $zshrc = $fakeHome . '/.zshrc';

        $envKeys = ['HOME', 'USERPROFILE', 'APPDATA', 'PATH', 'TPHP_NO_SHIM', 'CI'];
        $envBackup = [];
        foreach ($envKeys as $key) {
            $envBackup[$key] = getenv($key);
        }

        try {
            mkdir($fakeUserBin, 0777, true);
            mkdir($fakeRepo . '/bin', 0777, true);
            mkdir($fakeRepo . '/vendor/bin', 0777, true);

            file_put_contents($fakeBin, "#!/usr/bin/env php\n<?php echo 'ok';\n");
            file_put_contents($fakeVendorBin, "#!/usr/bin/env php\n<?php // existing vendor bin\n");
            file_put_contents($bashrc, "# original bashrc\n");
            file_put_contents($zshrc, "# original zshrc\n");

            putenv('HOME=' . $fakeHome);
            putenv('USERPROFILE=' . $fakeHome);
            putenv('APPDATA=' . $fakeHome . '/AppData/Roaming');
            putenv('PATH=' . $fakeUserBin);
            putenv('TPHP_NO_SHIM=0');
            putenv('CI=0');

            $firstInstalled = ShimInstaller::install($fakeBin);
            $shimPath = $fakeUserBin . '/tphp';

            expect($firstInstalled)->toContain($shimPath)
                ->and(is_file($shimPath))->toBeTrue()
                ->and(is_file($fakeVendorBin))->toBeTrue()
                ->and((string) file_get_contents($bashrc))->toBe("# original bashrc\n")
                ->and((string) file_get_contents($zshrc))->toBe("# original zshrc\n")
            ;

            $pastTime = time() - 120;
            touch($shimPath, $pastTime);
            clearstatcache(true, $shimPath);
            $mtimeBefore = filemtime($shimPath);

            $secondInstalled = ShimInstaller::install($fakeBin);
            clearstatcache(true, $shimPath);
            $mtimeAfter = filemtime($shimPath);

            expect($secondInstalled)->toBe($firstInstalled)
                ->and($mtimeAfter)->toBe($mtimeBefore)
            ;
        } finally {
            shimTestRestoreEnv($envBackup);
            shimTestRemoveDir($tmpDir);
        }
    });

    test('requiring vendor/autoload.php during normal CLI execution has zero shim installation side effects', function () {
        $tmpDir = shimTestCreateDir();
        $fakeHome = $tmpDir . '/home';
        $fakeUserBin = $fakeHome . '/bin';
        $autoloadPath = realpath(__DIR__ . '/../../../vendor/autoload.php');

        expect($autoloadPath)->not()->toBeFalse();

        try {
            mkdir($fakeUserBin, 0777, true);
            file_put_contents($fakeHome . '/.bashrc', "# clean rc\n");

            $env = getenv();
            if (! \is_array($env)) {
                $env = [];
            }
            $env['HOME'] = $fakeHome;
            $env['USERPROFILE'] = $fakeHome;
            $env['APPDATA'] = $fakeHome . '/AppData/Roaming';
            $env['PATH'] = $fakeUserBin;
            $env['TPHP_NO_SHIM'] = '0';
            $env['CI'] = '0';

            $script = 'require ' . var_export((string) $autoloadPath, true) . '; echo "booted";';
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $proc = proc_open([\PHP_BINARY, '-r', $script], $descriptors, $pipes, null, $env);
            expect($proc)->not()->toBeFalse();

            if (\is_resource($proc)) {
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($proc);

                expect($exitCode)->toBe(0)
                    ->and($stdout)->toBe('booted')
                    ->and(is_file($fakeUserBin . '/tphp'))->toBeFalse()
                    ->and(is_file($fakeHome . '/.local/bin/tphp'))->toBeFalse()
                    ->and((string) file_get_contents($fakeHome . '/.bashrc'))->toBe("# clean rc\n")
                ;
            }
        } finally {
            shimTestRemoveDir($tmpDir);
        }
    });

    test('uninstall() idempotently removes TypePHP shims even when TPHP_NO_SHIM=1 while preserving custom binaries, symlinks, and vendor/bin/tphp', function () {
        $tmpDir = shimTestCreateDir();
        $fakeHome = $tmpDir . '/home';
        $fakeUserBin = $fakeHome . '/bin';
        $fakeLocalBin = $fakeHome . '/.local/bin';
        $otherBin = $fakeHome . '/other-bin';
        $fakeRepo = $tmpDir . '/repo';
        $fakeBin = $fakeRepo . '/bin/tphp';
        $fakeVendorBin = $fakeRepo . '/vendor/bin/tphp';

        $envKeys = ['HOME', 'USERPROFILE', 'APPDATA', 'PATH', 'TPHP_NO_SHIM'];
        $envBackup = [];
        foreach ($envKeys as $key) {
            $envBackup[$key] = getenv($key);
        }

        try {
            mkdir($fakeUserBin, 0777, true);
            mkdir($fakeLocalBin, 0777, true);
            mkdir($otherBin, 0777, true);
            mkdir($fakeRepo . '/bin', 0777, true);
            mkdir($fakeRepo . '/vendor/bin', 0777, true);

            file_put_contents($fakeBin, "#!/usr/bin/env php\n<?php echo 'ok';\n");
            file_put_contents($fakeVendorBin, "#!/usr/bin/env php\n<?php // vendor bin\n");

            putenv('HOME=' . $fakeHome);
            putenv('USERPROFILE=' . $fakeHome);
            putenv('APPDATA=' . $fakeHome . '/AppData/Roaming');
            putenv('PATH=' . $fakeUserBin);
            putenv('TPHP_NO_SHIM=0');

            $installed = ShimInstaller::install($fakeBin);
            $userShim = $fakeUserBin . '/tphp';
            $localShim = $fakeLocalBin . '/tphp';
            expect($installed)->toContain($userShim)
                ->and($installed)->toContain($localShim)
            ;

            $customOther = $otherBin . '/tphp';
            file_put_contents($customOther, "#!/usr/bin/env sh\necho custom\n");
            file_put_contents($otherBin . '/tphp.bat', "@ECHO OFF\r\necho custom\r\n");

            file_put_contents($localShim . '.bat', "@ECHO OFF\r\nphp \"%~dp0tphp\" %*\r\n");

            putenv('PATH=' . $fakeUserBin . \PATH_SEPARATOR . $otherBin);
            putenv('TPHP_NO_SHIM=1');

            $removed = ShimInstaller::uninstall($fakeBin);

            expect($removed)->toContain($userShim)
                ->and($removed)->toContain($localShim)
                ->and($removed)->toContain($localShim . '.bat')
                ->and(is_file($userShim))->toBeFalse()
                ->and(is_file($localShim))->toBeFalse()
                ->and(is_file($localShim . '.bat'))->toBeFalse()
                ->and(is_file($customOther))->toBeTrue()
                ->and(is_file($otherBin . '/tphp.bat'))->toBeTrue()
                ->and(is_file($fakeBin))->toBeTrue()
                ->and(is_file($fakeVendorBin))->toBeTrue()
            ;

            expect(ShimInstaller::uninstall($fakeBin))->toBe([]);
        } finally {
            shimTestRestoreEnv($envBackup);
            shimTestRemoveDir($tmpDir);
        }
    });

    test('CLI shim:uninstall executes idempotently, rejects unknown flags, and appears in help output', function () {
        $tmpDir = shimTestCreateDir();
        $fakeHome = $tmpDir . '/home';
        $fakeUserBin = $fakeHome . '/.local/bin';
        $fakeRepo = $tmpDir . '/repo';
        $fakeBin = $fakeRepo . '/bin/tphp';

        $envKeys = ['HOME', 'USERPROFILE', 'APPDATA', 'PATH', 'TPHP_NO_SHIM'];
        $envBackup = [];
        foreach ($envKeys as $key) {
            $envBackup[$key] = getenv($key);
        }

        $out1 = fopen('php://memory', 'r+');
        $out2 = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        $helpOut = fopen('php://memory', 'r+');
        /** @var resource $out1 */
        /** @var resource $out2 */
        /** @var resource $err */
        /** @var resource $helpOut */

        try {
            mkdir($fakeUserBin, 0777, true);
            mkdir($fakeRepo . '/bin', 0777, true);
            file_put_contents($fakeBin, "#!/usr/bin/env php\n<?php echo 'ok';\n");

            putenv('HOME=' . $fakeHome);
            putenv('USERPROFILE=' . $fakeHome);
            putenv('APPDATA=' . $fakeHome . '/AppData/Roaming');
            putenv('PATH=' . $fakeUserBin);
            putenv('TPHP_NO_SHIM=0');

            ShimInstaller::install($fakeBin);
            $shimPath = $fakeUserBin . '/tphp';
            expect(is_file($shimPath))->toBeTrue();

            $cmd = new ShimUninstallCommand($fakeBin);
            expect($cmd->execute(['shim:uninstall'], $out1, $err))->toBe(0)
                ->and(is_file($shimPath))->toBeFalse()
            ;

            rewind($out1);
            expect((string) stream_get_contents($out1))->toContain('Removed');

            expect($cmd->execute(['shim:uninstall'], $out2, $err))->toBe(0);
            rewind($out2);
            expect((string) stream_get_contents($out2))->toContain('No global `tphp` shims found');

            expect(CommandRunner::run(['shim:uninstall', '--unknown'], $out2, $err))->toBe(1);

            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('shim:uninstall');
        } finally {
            fclose($out1);
            fclose($out2);
            fclose($err);
            fclose($helpOut);
            shimTestRestoreEnv($envBackup);
            shimTestRemoveDir($tmpDir);
        }
    });

    test('CLI shim:install installs idempotently from vendor/typephp/lang even when TPHP_NO_SHIM=1 and prints PATH hints accurately', function () {
        $tmpDir = shimTestCreateDir();
        $fakeHome = $tmpDir . '/home';
        $fakeLocalBin = $fakeHome . '/.local/bin';
        $projectBin = $tmpDir . '/app/vendor/typephp/lang/bin/tphp';

        $envKeys = ['HOME', 'USERPROFILE', 'APPDATA', 'PATH', 'TPHP_NO_SHIM'];
        $envBackup = [];
        foreach ($envKeys as $key) {
            $envBackup[$key] = getenv($key);
        }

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
            mkdir(\dirname($projectBin), 0777, true);
            file_put_contents($projectBin, "#!/usr/bin/env php\n<?php echo 'ok';\n");

            putenv('HOME=' . $fakeHome);
            putenv('USERPROFILE=' . $fakeHome);
            putenv('APPDATA=' . $fakeHome . '/AppData/Roaming');
            putenv('PATH=/usr/bin');
            putenv('TPHP_NO_SHIM=1');

            $cmd = new ShimInstallCommand($projectBin);

            expect($cmd->execute(['shim:install'], $out1, $err))->toBe(0)
                ->and(is_file($fakeLocalBin . '/tphp'))->toBeTrue()
            ;

            rewind($out1);
            $text1 = (string) stream_get_contents($out1);
            expect($text1)->toContain('created')
                ->and($text1)->toContain('Add ')
                ->and($text1)->toContain('PATH')
            ;

            putenv('PATH=' . $fakeLocalBin);
            expect($cmd->execute(['shim:install'], $out2, $err))->toBe(0);

            rewind($out2);
            $text2 = (string) stream_get_contents($out2);
            expect($text2)->toContain('already up to date')
                ->and($text2)->not()->toContain('Add ')
            ;

            expect(CommandRunner::run(['shim:install', '--unknown'], $out3, $err))->toBe(1);

            CommandRunner::printHelp($helpOut);
            rewind($helpOut);
            expect((string) stream_get_contents($helpOut))->toContain('shim:install');
        } finally {
            fclose($out1);
            fclose($out2);
            fclose($out3);
            fclose($err);
            fclose($helpOut);
            shimTestRestoreEnv($envBackup);
            shimTestRemoveDir($tmpDir);
        }
    });
});
