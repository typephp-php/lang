<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TypePHP\Lang\Lang;

/**
 * Maintains an isolated temporary shadow workspace mirroring project `.php` files, `vendor/`,
 * `composer.json`, and `lspMode: true` transpiled `.tphp` -> `.php` files for the upstream PHP LSP.
 *
 * @internal
 */
final class ShadowWorkspace
{
    private const SKIP_DIRS = [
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
    ];

    private readonly UriMapper $uriMapper;

    public function __construct(string $projectRoot, ?string $shadowRootOverride = null)
    {
        $realProject = realpath($projectRoot);
        $normProject = UriMapper::normalizePath($realProject !== false ? $realProject : $projectRoot);

        $shadowRoot = $shadowRootOverride !== null && $shadowRootOverride !== ''
            ? UriMapper::normalizePath($shadowRootOverride)
            : UriMapper::normalizePath(sys_get_temp_dir()) . '/tphp-lsp-' . substr(sha1($normProject), 0, 12);

        $this->uriMapper = new UriMapper($normProject, $shadowRoot);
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

        // Link top-level Composer metadata and vendor directory
        foreach (['composer.json', 'composer.lock', 'vendor'] as $topEntry) {
            $src = $projectRoot . '/' . $topEntry;
            $dst = $shadowRoot . '/' . $topEntry;
            if (file_exists($src)) {
                self::ensureSymlinkOrCopy($src, $dst);
            }
        }

        if (! is_dir($projectRoot)) {
            return;
        }

        $dirIter = new RecursiveDirectoryIterator($projectRoot, FilesystemIterator::SKIP_DOTS);
        $filterIter = new RecursiveCallbackFilterIterator(
            $dirIter,
            static function (mixed $current): bool {
                if (! ($current instanceof SplFileInfo)) {
                    return false;
                }
                if ($current->isDir()) {
                    return ! isset(self::SKIP_DIRS[$current->getFilename()]);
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
            $this->syncTphpFileFromDisk($tphpFile, $shadowPhp);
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
     * Writes transpiled PHP content for a `.tphp` file into its corresponding shadow `.php` path.
     */
    public function writeShadowFile(string $realTphpPath, string $transpiledPhp): string
    {
        $shadowPhp = $this->uriMapper->toShadowPath($realTphpPath);
        $parentDir = \dirname($shadowPhp);
        if (! is_dir($parentDir)) {
            @mkdir($parentDir, 0775, true);
        }

        if (is_link($shadowPhp)) {
            @unlink($shadowPhp);
        }

        @file_put_contents($shadowPhp, $transpiledPhp);

        return $shadowPhp;
    }

    private function syncTphpFileFromDisk(string $realTphpPath, string $shadowPhp): void
    {
        if (is_file($shadowPhp) && ! is_link($shadowPhp)) {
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
        if (is_link($dst)) {
            $target = @readlink($dst);
            if ($target !== false && UriMapper::normalizePath($target) === UriMapper::normalizePath($src)) {
                return;
            }
            @unlink($dst);
        } elseif (file_exists($dst)) {
            return;
        }

        if (@symlink($src, $dst)) {
            return;
        }

        if (is_file($src)) {
            @copy($src, $dst);
        }
    }
}
