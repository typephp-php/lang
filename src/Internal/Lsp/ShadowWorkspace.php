<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\Lang\Lang;

/**
 * Maintains an isolated temporary shadow workspace mirroring project `.php` files, `vendor/`,
 * `composer.json`, and `lspMode: true` transpiled `.tphp` -> `.php` files for the upstream PHP LSP.
 *
 * @internal
 */
final class ShadowWorkspace
{
    public const string VERSION_FILENAME = '.tphp-version';

    private const array SKIP_DIRS = [
        '.git' => true,
        'vendor' => true,
        'node_modules' => true,
        'build' => true,
        'dist' => true,
        '.idea' => true,
        '.vscode' => true,
        '.phpunit.cache' => true,
        '.phpstan.cache' => true,
        '.tphp-lsp' => true,
        '.tphp-check' => true,
    ];

    private const array SKIP_ROOT_DIRS = [
        'storage' => true,
        'var' => true,
        'cache' => true,
    ];

    private readonly UriMapper $uriMapper;

    public function __construct(string $projectRoot, ?string $shadowRootOverride = null)
    {
        $realProject = realpath($projectRoot);
        $normProject = UriMapper::normalizePath($realProject !== false ? $realProject : $projectRoot);

        $shadowRoot = $shadowRootOverride !== null && $shadowRootOverride !== ''
            ? UriMapper::normalizePath($shadowRootOverride)
            : self::defaultShadowRoot($normProject, 'tphp-lsp-');

        $this->uriMapper = new UriMapper($normProject, $shadowRoot);
    }

    public static function defaultShadowRoot(string $projectRoot, string $prefix = 'tphp-lsp-', ?string $tempDir = null): string
    {
        $realProject = realpath($projectRoot);
        $normProject = UriMapper::normalizePath($realProject !== false ? $realProject : $projectRoot);

        $rawTmp = ($tempDir !== null && $tempDir !== '') ? $tempDir : sys_get_temp_dir();
        $realTmp = realpath($rawTmp);
        $normTmp = UriMapper::normalizePath($realTmp !== false ? $realTmp : $rawTmp);

        return $normTmp . '/' . $prefix . substr(sha1($normProject), 0, 12);
    }

    public function uriMapper(): UriMapper
    {
        return $this->uriMapper;
    }

    /**
     * Synchronizes `composer.json`, `vendor/`, handwritten `.php` symlinks, and all `.tphp` files
     * into the shadow workspace (incremental mtime check on `.tphp` files).
     */
    public function syncAll(): void
    {
        $shadowRoot = $this->uriMapper->shadowRoot();
        $projectRoot = $this->uriMapper->projectRoot();

        if (! is_dir($shadowRoot)) {
            @mkdir($shadowRoot, 0775, true);
        }

        $this->syncTopLevelComposerEntries();

        $versionFile = $shadowRoot . '/' . self::VERSION_FILENAME;
        $forceRecompile = ! is_file($versionFile)
            || trim((string) @file_get_contents($versionFile)) !== Transpiler::CACHE_VERSION;

        if (! is_dir($projectRoot)) {
            return;
        }

        $dirIter = new RecursiveDirectoryIterator($projectRoot, FilesystemIterator::SKIP_DOTS);
        $filterIter = new RecursiveCallbackFilterIterator(
            $dirIter,
            static function (mixed $current) use ($projectRoot): bool {
                if (! ($current instanceof SplFileInfo)) {
                    return false;
                }
                if ($current->isDir()) {
                    $name = $current->getFilename();
                    if (isset(self::SKIP_DIRS[$name])) {
                        return false;
                    }
                    $parent = UriMapper::normalizePath($current->getPath());

                    return ! (UriMapper::pathsEqual($parent, $projectRoot) && isset(self::SKIP_ROOT_DIRS[$name]));
                }

                $ext = strtolower($current->getExtension());

                return $ext === 'tphp' || $ext === 'php';
            },
        );

        /** @var list<string> $tphpFiles */
        $tphpFiles = [];
        /** @var list<string> $phpFiles */
        $phpFiles = [];

        foreach (new RecursiveIteratorIterator($filterIter) as $fileInfo) {
            if (! ($fileInfo instanceof SplFileInfo) || ! $fileInfo->isFile()) {
                continue;
            }
            $real = $fileInfo->getRealPath();
            $path = UriMapper::normalizePath($real !== false ? $real : $fileInfo->getPathname());
            if (strtolower($fileInfo->getExtension()) === 'tphp') {
                $tphpFiles[] = $path;
            } else {
                $phpFiles[] = $path;
            }
        }

        /** @var array<string, true> $shadowedTargets */
        $shadowedTargets = [];

        foreach ($tphpFiles as $tphpFile) {
            $shadowPhp = $this->uriMapper->toShadowPath($tphpFile);
            $shadowedTargets[$shadowPhp] = true;
            $this->syncTphpFileFromDisk($tphpFile, $shadowPhp, $forceRecompile);
        }

        if ($forceRecompile && is_dir($shadowRoot)) {
            @file_put_contents($versionFile, Transpiler::CACHE_VERSION);
        }

        foreach ($phpFiles as $phpFile) {
            $shadowPhp = $this->uriMapper->toShadowPath($phpFile);
            if (isset($shadowedTargets[$shadowPhp])) {
                continue;
            }
            $parentDir = \dirname($shadowPhp);
            if (! is_dir($parentDir)) {
                @mkdir($parentDir, 0775, true);
            }
            self::ensureSymlinkOrCopy($phpFile, $shadowPhp);
        }
    }

    /**
     * Ensures top-level `composer.json`, `composer.lock`, and `vendor` symlinks/copies
     * stay synchronized with the project root (including after `composer install`/`update`).
     */
    public function syncTopLevelComposerEntries(): void
    {
        $shadowRoot = $this->uriMapper->shadowRoot();
        $projectRoot = $this->uriMapper->projectRoot();

        if (! is_dir($shadowRoot)) {
            @mkdir($shadowRoot, 0775, true);
        }

        foreach (['composer.json', 'composer.lock', 'vendor'] as $topEntry) {
            $src = $projectRoot . '/' . $topEntry;
            $dst = $shadowRoot . '/' . $topEntry;

            if (file_exists($src)) {
                self::ensureSymlinkOrCopy($src, $dst);
            } elseif (is_link($dst) || is_file($dst) || self::isWindowsDirectoryLink($dst)) {
                self::removeLinkOrFile($dst);
            } elseif (\DIRECTORY_SEPARATOR === '\\' && $topEntry === 'vendor') {
                @rmdir($dst);
            }
        }
    }

    /**
     * Synchronizes a handwritten `.php` file event (`1` created, `2` changed, `3` deleted)
     * into the shadow workspace when not shadowed by a `.tphp` file of the same name.
     */
    public function syncPhpFile(string $realPhpPath, int $changeType, bool $allowSkippedDirs = false): void
    {
        $norm = UriMapper::normalizePath($realPhpPath);
        $projectRoot = $this->uriMapper->projectRoot();
        $rel = UriMapper::relativePathIfInside($norm, $projectRoot);
        if ($rel === null) {
            return;
        }

        if (! $allowSkippedDirs) {
            $segments = explode('/', $rel);
            $dirCount = \count($segments) - 1;
            if ($dirCount > 0 && isset(self::SKIP_ROOT_DIRS[$segments[0]])) {
                return;
            }
            for ($i = 0; $i < $dirCount; $i++) {
                if (isset(self::SKIP_DIRS[$segments[$i]])) {
                    return;
                }
            }
        }

        if (str_ends_with(strtolower($norm), '.php')) {
            $tphpSibling = substr($norm, 0, -4) . '.tphp';
            if (is_file($tphpSibling)) {
                return;
            }
        }

        $shadowPhp = $this->uriMapper->toShadowPath($norm);

        if ($changeType === 3) {
            if (is_link($shadowPhp) || is_file($shadowPhp)) {
                @unlink($shadowPhp);
            }

            return;
        }

        if (! is_file($norm)) {
            return;
        }

        $parentDir = \dirname($shadowPhp);
        if (! is_dir($parentDir)) {
            @mkdir($parentDir, 0775, true);
        }
        self::ensureSymlinkOrCopy($norm, $shadowPhp);
    }

    /**
     * Writes transpiled PHP content for a `.tphp` file into its corresponding shadow `.php` path.
     * Refuses to write to any `.tphp` path or outside the isolated shadow workspace root.
     */
    public function writeShadowFile(string $realTphpPath, string $transpiledPhp): string
    {
        $shadowPhp = $this->uriMapper->toShadowPath($realTphpPath);
        $shadowRoot = $this->uriMapper->shadowRoot();

        if (
            UriMapper::isTphpPath($shadowPhp)
            || UriMapper::relativePathIfInside($shadowPhp, $shadowRoot) === null
            || UriMapper::pathsEqual($shadowPhp, $realTphpPath)
        ) {
            $normReal = UriMapper::normalizePath($realTphpPath);
            $hashKey = (\strlen($normReal) >= 2 && ctype_alpha($normReal[0]) && $normReal[1] === ':')
                ? strtolower($normReal)
                : $normReal;
            $shadowPhp = $shadowRoot . '/_external/' . sha1($hashKey) . '.php';
        }

        $parentDir = \dirname($shadowPhp);
        if (! is_dir($parentDir)) {
            @mkdir($parentDir, 0775, true);
        }

        if (is_link($shadowPhp)) {
            self::removeLinkOrFile($shadowPhp);
        }

        @file_put_contents($shadowPhp, $transpiledPhp);

        return $shadowPhp;
    }

    private function syncTphpFileFromDisk(string $realTphpPath, string $shadowPhp, bool $force = false): void
    {
        if (! $force && is_file($shadowPhp) && ! is_link($shadowPhp)) {
            clearstatcache(true, $realTphpPath);
            clearstatcache(true, $shadowPhp);
            $srcMtime = @filemtime($realTphpPath);
            $outMtime = @filemtime($shadowPhp);
            if ($srcMtime !== false && $outMtime !== false && $outMtime >= $srcMtime) {
                return;
            }
        }

        $source = @file_get_contents($realTphpPath);
        if ($source === false) {
            return;
        }

        $result = Lang::transpileWithMap($source, $realTphpPath, tolerant: true, lspMode: true);
        $this->writeShadowFile($realTphpPath, $result->code);
    }

    private static function ensureSymlinkOrCopy(string $src, string $dst): void
    {
        if (is_link($dst) || self::isWindowsDirectoryLink($dst)) {
            $rawTarget = is_link($dst) ? @readlink($dst) : @realpath($dst);
            $expected = is_link($dst) ? $src : (@realpath($src) ?: $src);
            if ($rawTarget !== false && UriMapper::pathsEqual(self::stripWindowsExtendedPrefix($rawTarget), $expected)) {
                return;
            }
            self::removeLinkOrFile($dst);
        } elseif (file_exists($dst)) {
            if (is_file($src) && is_file($dst)) {
                clearstatcache(true, $src);
                clearstatcache(true, $dst);
                $srcMtime = @filemtime($src);
                $dstMtime = @filemtime($dst);
                if ($srcMtime !== false && $dstMtime !== false && $dstMtime < $srcMtime) {
                    @copy($src, $dst);
                }
            }

            return;
        }

        if (@symlink($src, $dst)) {
            return;
        }

        if (is_dir($src)) {
            if (\DIRECTORY_SEPARATOR === '\\') {
                if (! file_exists($dst) && ! is_link($dst)) {
                    @rmdir($dst);
                }
                self::createWindowsJunction($src, $dst);
            }

            return;
        }

        if (is_file($src)) {
            @copy($src, $dst);
        }
    }

    private static function createWindowsJunction(string $src, string $dst): bool
    {
        $winSrc = str_replace('/', '\\', $src);
        $winDst = str_replace('/', '\\', $dst);

        if (
            str_contains($winSrc, '"')
            || str_contains($winDst, '"')
            || str_contains($winSrc, "\n")
            || str_contains($winDst, "\n")
            || str_contains($winSrc, "\r")
            || str_contains($winDst, "\r")
        ) {
            return false;
        }

        $cmd = 'cmd /d /v:off /s /c "mklink /J "' . $winDst . '" "' . $winSrc . '""';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($cmd, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (! \is_resource($proc)) {
            return false;
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($proc) === 0 && is_dir($dst);
    }

    private static function isWindowsDirectoryLink(string $path): bool
    {
        if (\DIRECTORY_SEPARATOR !== '\\') {
            return false;
        }

        if (is_link($path)) {
            return true;
        }

        if (! is_dir($path)) {
            return false;
        }

        $parentReal = @realpath(\dirname($path));
        $targetReal = @realpath($path);
        if ($parentReal === false || $targetReal === false) {
            return false;
        }

        $expected = UriMapper::normalizePath($parentReal . '/' . basename($path));

        return ! UriMapper::pathsEqual($targetReal, $expected);
    }

    private static function stripWindowsExtendedPrefix(string $path): string
    {
        if (\DIRECTORY_SEPARATOR === '\\' && str_starts_with($path, '\\\\?\\')) {
            return substr($path, 4);
        }

        return $path;
    }

    private static function removeLinkOrFile(string $path): void
    {
        if (\DIRECTORY_SEPARATOR === '\\' && (is_dir($path) || (is_link($path) && ! is_file($path)))) {
            @rmdir($path);

            return;
        }

        @unlink($path);
    }

    /**
     * Removes temporary `tphp-lsp-*` and `tphp-check-*` shadow workspaces safely without
     * traversing symlinks or Windows NTFS junctions into real `vendor/` directories.
     *
     * @return list<string> Removed directory paths
     */
    public static function cleanShadowWorkspaces(string $projectRoot, bool $all = false, ?string $tempDir = null): array
    {
        $realProject = realpath($projectRoot);
        $normProject = UriMapper::normalizePath($realProject !== false ? $realProject : $projectRoot);

        $rawTmp = ($tempDir !== null && $tempDir !== '') ? $tempDir : sys_get_temp_dir();
        $realTmp = realpath($rawTmp);
        $normTmp = UriMapper::normalizePath($realTmp !== false ? $realTmp : $rawTmp);

        /** @var list<string> $candidates */
        $candidates = [];

        if (! $all) {
            $candidates[] = self::defaultShadowRoot($normProject, 'tphp-lsp-', $normTmp);
            $candidates[] = self::defaultShadowRoot($normProject, 'tphp-check-', $normTmp);
        } elseif (is_dir($normTmp)) {
            foreach (new FilesystemIterator($normTmp, FilesystemIterator::SKIP_DOTS) as $item) {
                if (! ($item instanceof SplFileInfo)) {
                    continue;
                }
                if (self::isManagedShadowDirName($item->getFilename())) {
                    $candidates[] = UriMapper::normalizePath($item->getPathname());
                }
            }
            sort($candidates);
        }

        /** @var list<string> $removed */
        $removed = [];

        foreach ($candidates as $dir) {
            if (is_link($dir) || self::isWindowsDirectoryLink($dir) || ! is_dir($dir)) {
                continue;
            }
            if (UriMapper::relativePathIfInside($dir, $normTmp) === null) {
                continue;
            }
            if (UriMapper::pathsEqual($dir, $normProject) || UriMapper::relativePathIfInside($normProject, $dir) !== null) {
                continue;
            }

            if (self::deleteDirectorySafe($dir)) {
                $removed[] = $dir;
            }
        }

        return $removed;
    }

    /**
     * Recursively deletes a directory while safely unlinking symlinks and removing
     * Windows NTFS junctions without recursing into link targets (like `vendor/`).
     */
    public static function deleteDirectorySafe(string $dir): bool
    {
        if (is_link($dir) || self::isWindowsDirectoryLink($dir)) {
            self::removeLinkOrFile($dir);

            return ! file_exists($dir);
        }

        if (! is_dir($dir)) {
            return ! file_exists($dir);
        }

        foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $item) {
            if (! ($item instanceof SplFileInfo)) {
                continue;
            }

            $path = $item->getPathname();

            if ($item->isLink() || self::isWindowsDirectoryLink($path)) {
                self::removeLinkOrFile($path);

                continue;
            }

            if ($item->isDir()) {
                self::deleteDirectorySafe($path);

                continue;
            }

            if (! @unlink($path) && \DIRECTORY_SEPARATOR === '\\') {
                @rmdir($path);
            }
        }

        return @rmdir($dir);
    }

    private static function isManagedShadowDirName(string $name): bool
    {
        if (str_starts_with($name, 'tphp-lsp-') && \strlen($name) === 21) {
            return ctype_xdigit(substr($name, 9));
        }

        if (str_starts_with($name, 'tphp-check-') && \strlen($name) === 23) {
            return ctype_xdigit(substr($name, 11));
        }

        return false;
    }
}
