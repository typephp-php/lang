<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Lsp\BackendInstaller;
use TypePHP\Lang\Internal\Lsp\BackendLocator;

function backendTestCreateDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function backendTestRemoveDir(string $dir): void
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

describe('BackendInstaller & Auto-Download Discovery', function () {
    test('resolves exact phpantom_lsp release asset names across Linux, macOS, and Windows architectures', function () {
        expect(BackendInstaller::resolveAssetInfo('Linux', 'x86_64'))->toBe([
            'asset' => 'phpantom_lsp-x86_64-unknown-linux-gnu.tar.gz',
            'format' => 'tar.gz',
            'binaryName' => 'phpantom_lsp',
        ])
            ->and(BackendInstaller::resolveAssetInfo('Linux', 'aarch64'))->toBe([
                'asset' => 'phpantom_lsp-aarch64-unknown-linux-gnu.tar.gz',
                'format' => 'tar.gz',
                'binaryName' => 'phpantom_lsp',
            ])
            ->and(BackendInstaller::resolveAssetInfo('Darwin', 'arm64'))->toBe([
                'asset' => 'phpantom_lsp-aarch64-apple-darwin.tar.gz',
                'format' => 'tar.gz',
                'binaryName' => 'phpantom_lsp',
            ])
            ->and(BackendInstaller::resolveAssetInfo('Darwin', 'x86_64'))->toBe([
                'asset' => 'phpantom_lsp-x86_64-apple-darwin.tar.gz',
                'format' => 'tar.gz',
                'binaryName' => 'phpantom_lsp',
            ])
            ->and(BackendInstaller::resolveAssetInfo('Windows', 'AMD64'))->toBe([
                'asset' => 'phpantom_lsp-x86_64-pc-windows-msvc.zip',
                'format' => 'zip',
                'binaryName' => 'phpantom_lsp.exe',
            ])
            ->and(BackendInstaller::resolveAssetInfo('Windows', 'ARM64'))->toBe([
                'asset' => 'phpantom_lsp-aarch64-pc-windows-msvc.zip',
                'format' => 'zip',
                'binaryName' => 'phpantom_lsp.exe',
            ])
            ->and(BackendInstaller::resolveAssetInfo('Linux', 'riscv64'))->toBeNull()
        ;
    });

    test('builds GitHub release URLs for latest and pinned versions', function () {
        $prevVer = getenv('TPHP_LSP_VERSION');

        try {
            putenv('TPHP_LSP_VERSION');
            expect(BackendInstaller::buildDownloadUrl('phpantom_lsp-x86_64-unknown-linux-gnu.tar.gz'))
                ->toBe('https://github.com/PHPantom-dev/phpantom_lsp/releases/latest/download/phpantom_lsp-x86_64-unknown-linux-gnu.tar.gz')
                ->and(BackendInstaller::buildDownloadUrl('phpantom_lsp-x86_64-unknown-linux-gnu.tar.gz', '1.1.0'))
                ->toBe('https://github.com/PHPantom-dev/phpantom_lsp/releases/download/v1.1.0/phpantom_lsp-x86_64-unknown-linux-gnu.tar.gz')
                ->and(BackendInstaller::buildDownloadUrl('phpantom_lsp-x86_64-unknown-linux-gnu.tar.gz', 'v1.1.0'))
                ->toBe('https://github.com/PHPantom-dev/phpantom_lsp/releases/download/v1.1.0/phpantom_lsp-x86_64-unknown-linux-gnu.tar.gz')
            ;
        } finally {
            if ($prevVer === false) {
                putenv('TPHP_LSP_VERSION');
            } else {
                putenv('TPHP_LSP_VERSION=' . $prevVer);
            }
        }
    });

    test('install() extracts tar.gz atomically, is idempotent on repeat calls, and respects TPHP_NO_AUTO_DOWNLOAD', function () {
        if (\DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('tar.gz executable-bit test runs on Unix/WSL');
        }

        $tmpDir = backendTestCreateDir('tphp-backend-install');
        $srcDir = $tmpDir . '/src';
        $cacheDir = $tmpDir . '/cache';
        $binDir = $cacheDir . '/tphp/bin';
        $prevOptOut = getenv('TPHP_NO_AUTO_DOWNLOAD');
        $prevXdg = getenv('XDG_CACHE_HOME');
        $prevPath = getenv('PATH');
        $prevHome = getenv('HOME');
        $prevOverride = getenv('TPHP_LSP_BACKEND');

        try {
            mkdir($srcDir, 0777, true);
            file_put_contents($srcDir . '/phpantom_lsp', "#!/usr/bin/env sh\necho phpantom_lsp 1.1.0\n");

            $fixtureArchive = $tmpDir . '/fixture.tar.gz';
            $proc = proc_open(['tar', '-czf', $fixtureArchive, '-C', $srcDir, 'phpantom_lsp'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            expect($proc)->not()->toBeFalse();
            if (\is_resource($proc)) {
                fclose($pipes[0]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                expect(proc_close($proc))->toBe(0);
            }

            putenv('TPHP_NO_AUTO_DOWNLOAD=0');
            $downloadCalls = 0;
            $capturedUrl = null;

            $mockDownloader = static function (string $url, string $destPath) use ($fixtureArchive, &$downloadCalls, &$capturedUrl): bool {
                $downloadCalls++;
                $capturedUrl = $url;

                return copy($fixtureArchive, $destPath);
            };

            // 1. First install downloads and extracts atomically
            $installed = BackendInstaller::install(
                targetDir: $binDir,
                version: 'v1.1.0',
                downloader: $mockDownloader,
                osFamily: 'Linux',
                machine: 'x86_64',
            );

            expect($installed)->toBe($binDir . '/phpantom_lsp')
                ->and(is_file((string) $installed))->toBeTrue()
                ->and(is_executable((string) $installed))->toBeTrue()
                ->and($downloadCalls)->toBe(1)
                ->and($capturedUrl)->toBe('https://github.com/PHPantom-dev/phpantom_lsp/releases/download/v1.1.0/phpantom_lsp-x86_64-unknown-linux-gnu.tar.gz')
            ;

            // 2. Second install is strictly idempotent (zero re-downloads)
            $second = BackendInstaller::install(
                targetDir: $binDir,
                version: 'v1.1.0',
                downloader: $mockDownloader,
                osFamily: 'Linux',
                machine: 'x86_64',
            );

            expect($second)->toBe($installed)
                ->and($downloadCalls)->toBe(1)
            ;

            // 3. BackendLocator discovers the installed binary via XDG_CACHE_HOME
            putenv('TPHP_LSP_BACKEND');
            putenv('PATH=/nonexistent');
            putenv('HOME=' . $tmpDir . '/empty-home');
            putenv('XDG_CACHE_HOME=' . $cacheDir);

            expect(BackendLocator::resolve())->toBe([$binDir . '/phpantom_lsp']);

            // 4. Opt-out via TPHP_NO_AUTO_DOWNLOAD=1 skips installation completely
            putenv('TPHP_NO_AUTO_DOWNLOAD=1');
            $optOutResult = BackendInstaller::install(
                targetDir: $tmpDir . '/never-created',
                downloader: $mockDownloader,
                osFamily: 'Linux',
                machine: 'x86_64',
            );

            expect($optOutResult)->toBeNull()
                ->and($downloadCalls)->toBe(1)
            ;
        } finally {
            foreach (
                [
                    'TPHP_NO_AUTO_DOWNLOAD' => $prevOptOut,
                    'XDG_CACHE_HOME' => $prevXdg,
                    'PATH' => $prevPath,
                    'HOME' => $prevHome,
                    'TPHP_LSP_BACKEND' => $prevOverride,
                ] as $k => $v
            ) {
                if ($v === false) {
                    putenv($k);
                } else {
                    putenv($k . '=' . $v);
                }
            }
            backendTestRemoveDir($tmpDir);
        }
    });

    test('BackendLocator discovers phpantom_lsp nested multiple levels inside VS Code globalStorage', function () {
        $tmpDir = backendTestCreateDir('tphp-locator-vscode');
        $fakeHome = $tmpDir . '/home';
        $binName = \DIRECTORY_SEPARATOR === '\\' ? 'phpantom_lsp.exe' : 'phpantom_lsp';

        $nestedDir = \DIRECTORY_SEPARATOR === '\\'
            ? ($tmpDir . '/appdata/Code/User/globalStorage/phpantom.phpantom/1.2.3/bin')
            : ($fakeHome . '/.config/Code/User/globalStorage/phpantom.phpantom/1.2.3/bin');
        $nestedBin = $nestedDir . '/' . $binName;

        $backup = [];
        foreach (['TPHP_LSP_BACKEND', 'PATH', 'HOME', 'USERPROFILE', 'APPDATA', 'XDG_CACHE_HOME', 'LOCALAPPDATA'] as $k) {
            $backup[$k] = getenv($k);
        }

        try {
            mkdir($nestedDir, 0777, true);
            file_put_contents($nestedBin, "binary\n");

            putenv('TPHP_LSP_BACKEND');
            putenv('PATH=/nonexistent');
            putenv('HOME=' . $fakeHome);
            putenv('USERPROFILE=' . $fakeHome);
            putenv('APPDATA=' . $tmpDir . '/appdata');
            putenv('XDG_CACHE_HOME=' . $tmpDir . '/no-cache');
            putenv('LOCALAPPDATA=' . $tmpDir . '/no-cache');

            expect(BackendLocator::resolve())->toBe([$nestedBin]);
        } finally {
            foreach ($backup as $k => $v) {
                if ($v === false) {
                    putenv($k);
                } else {
                    putenv($k . '=' . $v);
                }
            }
            backendTestRemoveDir($tmpDir);
        }
    });
});
