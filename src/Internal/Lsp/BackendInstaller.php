<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Automatically downloads and extracts the matching `phpantom_lsp` release binary into the
 * user cache directory (`~/.cache/tphp/bin` / `%LOCALAPPDATA%/tphp/bin`) so editors work
 * out of the box without manual LSP installation.
 *
 * @internal
 */
final class BackendInstaller
{
    private const REPO_DOWNLOAD_BASE = 'https://github.com/PHPantom-dev/phpantom_lsp/releases';

    /**
     * Resolves the official GitHub Release asset name for the current (or provided) OS & CPU arch.
     *
     * @return array{asset: string, format: 'tar.gz'|'zip', binaryName: string}|null
     */
    public static function resolveAssetInfo(?string $osFamily = null, ?string $machine = null): ?array
    {
        $os = strtolower($osFamily ?? \PHP_OS_FAMILY);
        $arch = self::normalizeArch($machine ?? php_uname('m'));

        if ($arch === null) {
            return null;
        }

        if ($os === 'linux') {
            return [
                'asset' => "phpantom_lsp-{$arch}-unknown-linux-gnu.tar.gz",
                'format' => 'tar.gz',
                'binaryName' => 'phpantom_lsp',
            ];
        }

        if ($os === 'darwin') {
            return [
                'asset' => "phpantom_lsp-{$arch}-apple-darwin.tar.gz",
                'format' => 'tar.gz',
                'binaryName' => 'phpantom_lsp',
            ];
        }

        if ($os === 'windows') {
            return [
                'asset' => "phpantom_lsp-{$arch}-pc-windows-msvc.zip",
                'format' => 'zip',
                'binaryName' => 'phpantom_lsp.exe',
            ];
        }

        return null;
    }

    /**
     * Builds the GitHub Release download URL for `$asset` (latest by default, or pinned via `$version` / `TPHP_LSP_VERSION`).
     */
    public static function buildDownloadUrl(string $asset, ?string $version = null): string
    {
        $resolvedVersion = $version;
        if ($resolvedVersion === null || trim($resolvedVersion) === '') {
            $envVer = getenv('TPHP_LSP_VERSION');
            if (\is_string($envVer) && trim($envVer) !== '') {
                $resolvedVersion = trim($envVer);
            }
        }

        if ($resolvedVersion !== null && trim($resolvedVersion) !== '' && strtolower(trim($resolvedVersion)) !== 'latest') {
            $tag = str_starts_with($resolvedVersion, 'v') ? $resolvedVersion : ('v' . $resolvedVersion);

            return self::REPO_DOWNLOAD_BASE . '/download/' . $tag . '/' . $asset;
        }

        return self::REPO_DOWNLOAD_BASE . '/latest/download/' . $asset;
    }

    /**
     * Resolves the user-writable cache bin directory (`$XDG_CACHE_HOME/tphp/bin`, `~/.cache/tphp/bin`,
     * or `%LOCALAPPDATA%/tphp/bin` on Windows).
     */
    public static function defaultInstallDir(): ?string
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            $localAppData = getenv('LOCALAPPDATA');
            if (\is_string($localAppData) && trim($localAppData) !== '') {
                return rtrim(str_replace('\\', '/', trim($localAppData)), '/') . '/tphp/bin';
            }

            $userProfile = getenv('USERPROFILE');
            if (\is_string($userProfile) && trim($userProfile) !== '') {
                return rtrim(str_replace('\\', '/', trim($userProfile)), '/') . '/.cache/tphp/bin';
            }

            return null;
        }

        $xdgCache = getenv('XDG_CACHE_HOME');
        if (\is_string($xdgCache) && trim($xdgCache) !== '') {
            return rtrim(str_replace('\\', '/', trim($xdgCache)), '/') . '/tphp/bin';
        }

        $home = getenv('HOME');
        if (\is_string($home) && trim($home) !== '') {
            return rtrim(str_replace('\\', '/', trim($home)), '/') . '/.cache/tphp/bin';
        }

        return null;
    }

    public static function isAutoDownloadDisabled(): bool
    {
        return filter_var(getenv('TPHP_NO_AUTO_DOWNLOAD'), \FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Idempotently ensures `phpantom_lsp` is installed into `$targetDir` (or `defaultInstallDir()`).
     * Returns the path to the installed binary, or `null` if skipped/failed.
     *
     * @param (callable(string, string): bool)|null $downloader Optional custom `(url, destPath) => bool` downloader (used by tests)
     */
    public static function install(
        ?string $targetDir = null,
        ?string $version = null,
        ?callable $downloader = null,
        ?string $osFamily = null,
        ?string $machine = null,
    ): ?string {
        if (self::isAutoDownloadDisabled()) {
            return null;
        }

        $assetInfo = self::resolveAssetInfo($osFamily, $machine);
        if ($assetInfo === null) {
            return null;
        }

        $installDir = $targetDir !== null && trim($targetDir) !== ''
            ? rtrim(str_replace('\\', '/', trim($targetDir)), '/')
            : self::defaultInstallDir();

        if ($installDir === null || $installDir === '') {
            return null;
        }

        $targetBinary = $installDir . '/' . $assetInfo['binaryName'];
        if (is_file($targetBinary) && (@filesize($targetBinary) ?: 0) > 0) {
            return $targetBinary;
        }

        if (! is_dir($installDir) && ! @mkdir($installDir, 0755, true)) {
            return null;
        }

        $token = bin2hex(random_bytes(4));
        $archivePath = $installDir . '/.' . $assetInfo['asset'] . '.tmp-' . $token;
        $stageDir = $installDir . '/.stage-' . $token;

        try {
            $url = self::buildDownloadUrl($assetInfo['asset'], $version);
            $downloaded = $downloader !== null
                ? $downloader($url, $archivePath)
                : self::downloadFile($url, $archivePath);

            if (! $downloaded || ! is_file($archivePath) || (@filesize($archivePath) ?: 0) === 0) {
                return null;
            }

            if (! @mkdir($stageDir, 0755, true)) {
                return null;
            }

            if (! self::extractArchive($archivePath, $stageDir, $assetInfo['format'])) {
                return null;
            }

            $extractedBinary = self::findExtractedBinary($stageDir, $assetInfo['binaryName']);
            if ($extractedBinary === null) {
                return null;
            }

            if (is_file($targetBinary)) {
                @unlink($targetBinary);
            }

            if (! @rename($extractedBinary, $targetBinary)) {
                if (! @copy($extractedBinary, $targetBinary)) {
                    return null;
                }
            }

            if (\DIRECTORY_SEPARATOR !== '\\') {
                @chmod($targetBinary, 0755);
            }

            return $targetBinary;
        } finally {
            if (is_file($archivePath)) {
                @unlink($archivePath);
            }
            if (is_dir($stageDir)) {
                self::removeDirRecursive($stageDir);
            }
        }
    }

    private static function normalizeArch(string $machine): ?string
    {
        $lower = strtolower(trim($machine));

        return match ($lower) {
            'x86_64', 'amd64', 'x64' => 'x86_64',
            'aarch64', 'arm64' => 'aarch64',
            default => null,
        };
    }

    private static function downloadFile(string $url, string $destPath): bool
    {
        if (filter_var(\ini_get('allow_url_fopen'), \FILTER_VALIDATE_BOOLEAN)) {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => "User-Agent: typephp-lang\r\nAccept: application/octet-stream\r\n",
                    'follow_location' => 1,
                    'max_redirects' => 10,
                    'timeout' => 60,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);

            $in = @fopen($url, 'rb', false, $ctx);
            if (\is_resource($in)) {
                $out = @fopen($destPath, 'wb');
                if (\is_resource($out)) {
                    $bytes = @stream_copy_to_stream($in, $out);
                    fclose($out);
                    fclose($in);
                    if (\is_int($bytes) && $bytes > 0) {
                        return true;
                    }
                } else {
                    fclose($in);
                }
            }
        }

        return self::runProcess(['curl', '-fsSL', '-o', $destPath, $url]);
    }

    /**
     * @param 'tar.gz'|'zip' $format
     */
    private static function extractArchive(string $archivePath, string $stageDir, string $format): bool
    {
        if ($format === 'tar.gz') {
            return self::runProcess(['tar', '-xzf', $archivePath, '-C', $stageDir]);
        }

        // Windows 10/11 ships native bsdtar (`tar -xf` handles `.zip`), Unix supports `unzip`
        if (\DIRECTORY_SEPARATOR === '\\') {
            if (self::runProcess(['tar', '-xf', $archivePath, '-C', $stageDir])) {
                return true;
            }
        }

        if (self::runProcess(['unzip', '-q', '-o', $archivePath, '-d', $stageDir])) {
            return true;
        }

        return self::runProcess(['tar', '-xf', $archivePath, '-C', $stageDir]);
    }

    /**
     * @param list<string> $command
     */
    private static function runProcess(array $command): bool
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($command, $descriptors, $pipes);
        if (! \is_resource($proc)) {
            return false;
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($proc) === 0;
    }

    private static function findExtractedBinary(string $stageDir, string $binaryName): ?string
    {
        $direct = $stageDir . '/' . $binaryName;
        if (is_file($direct)) {
            return $direct;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $item) {
            if ($item instanceof SplFileInfo && $item->isFile() && $item->getFilename() === $binaryName) {
                return $item->getPathname();
            }
        }

        return null;
    }

    private static function removeDirRecursive(string $dir): void
    {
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
}
