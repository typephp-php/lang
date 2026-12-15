<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Cli\ShimInstaller;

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
    // Edge Case #8a: Idempotent writes, no shell rc mutation, no vendor/bin deletion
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

            // PATH has $fakeUserBin (not .local/bin) so old code would try to edit .bashrc/.zshrc
            putenv('HOME=' . $fakeHome);
            putenv('USERPROFILE=' . $fakeHome);
            putenv('APPDATA=' . $fakeHome . '/AppData/Roaming');
            putenv('PATH=' . $fakeUserBin);
            putenv('TPHP_NO_SHIM=0');
            putenv('CI=0');

            // 1. First install writes the shim cleanly
            $firstInstalled = ShimInstaller::install($fakeBin);
            $shimPath = $fakeUserBin . '/tphp';

            expect($firstInstalled)->toContain($shimPath)
                ->and(is_file($shimPath))->toBeTrue()
                // Must NOT delete vendor/bin/tphp
                ->and(is_file($fakeVendorBin))->toBeTrue()
                // Must NOT mutate user shell startup files
                ->and((string) file_get_contents($bashrc))->toBe("# original bashrc\n")
                ->and((string) file_get_contents($zshrc))->toBe("# original zshrc\n")
            ;

            // 2. Second install is strictly idempotent (must not rewrite identical shim or bump mtime)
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

    // Edge Case #8b: Runtime bootstrap.php must not install shims as a side effect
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
});
