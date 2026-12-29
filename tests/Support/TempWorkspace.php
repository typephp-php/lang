<?php

declare(strict_types=1);

namespace TypePHP\Lang\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use TypePHP\Lang\Internal\Lsp\ShadowWorkspace;

/**
 * Parallel-safe temporary workspace helper with Windows NTFS junction fallback
 * and safe recursive cleanup (delegating deletion to `ShadowWorkspace::deleteDirectorySafe()`).
 */
final class TempWorkspace
{
    public readonly string $root;

    private function __construct(string $root)
    {
        $this->root = $root;
    }

    public static function create(string $prefix = 'tphp-test'): self
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
        if (! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
            throw new RuntimeException("Failed to create temporary workspace directory: {$dir}");
        }

        $real = realpath($dir);

        return new self(str_replace('\\', '/', $real !== false ? $real : $dir));
    }

    /**
     * Runs `$callback` with a fresh workspace and guarantees cleanup in `finally`.
     *
     * @template T
     *
     * @param callable(self): T $callback
     *
     * @return T
     */
    public static function with(string $prefix, callable $callback): mixed
    {
        $workspace = self::create($prefix);

        try {
            return $callback($workspace);
        } finally {
            $workspace->cleanup();
        }
    }

    public function path(string $relativePath = ''): string
    {
        $trimmed = ltrim(str_replace('\\', '/', $relativePath), '/');

        return $trimmed === '' ? $this->root : ($this->root . '/' . $trimmed);
    }

    public function writeFile(string $relativePath, string $content): string
    {
        $target = $this->path($relativePath);
        $dir = \dirname($target);
        if (! is_dir($dir) && ! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
            throw new RuntimeException("Failed to create directory: {$dir}");
        }

        file_put_contents($target, $content);

        return $target;
    }

    public function mkdir(string $relativePath): string
    {
        $target = $this->path($relativePath);
        if (! is_dir($target) && ! @mkdir($target, 0777, true) && ! is_dir($target)) {
            throw new RuntimeException("Failed to create directory: {$target}");
        }

        return $target;
    }

    public function copyFixture(string $fixtureRelativePath, string $targetRelativePath = ''): string
    {
        $source = FixtureLoader::path($fixtureRelativePath);
        $target = $this->path($targetRelativePath);

        if (is_file($source)) {
            $dir = \dirname($target);
            if (! is_dir($dir) && ! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
                throw new RuntimeException("Failed to create directory: {$dir}");
            }
            copy($source, $target);

            return $target;
        }

        if (! is_dir($source)) {
            throw new RuntimeException("Fixture path does not exist: {$source}");
        }

        if (! is_dir($target) && ! @mkdir($target, 0777, true) && ! is_dir($target)) {
            throw new RuntimeException("Failed to create directory: {$target}");
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            if (! ($item instanceof SplFileInfo)) {
                continue;
            }
            $srcPath = str_replace('\\', '/', $item->getPathname());
            $rel = ltrim(substr($srcPath, \strlen($source)), '/');
            $dstPath = $target . '/' . $rel;

            if ($item->isDir()) {
                if (! is_dir($dstPath)) {
                    @mkdir($dstPath, 0777, true);
                }
            } else {
                $parent = \dirname($dstPath);
                if (! is_dir($parent)) {
                    @mkdir($parent, 0777, true);
                }
                copy($srcPath, $dstPath);
            }
        }

        return $target;
    }

    /**
     * Symlinks the repository's `vendor/` directory into the workspace, falling back to
     * an NTFS directory junction (`mklink /J`) on unprivileged Windows hosts.
     */
    public function linkVendor(string $relativeTarget = 'vendor'): string
    {
        $repoVendor = realpath(\dirname(__DIR__, 2) . '/vendor');
        if ($repoVendor === false || ! is_dir($repoVendor)) {
            throw new RuntimeException('Repository vendor/ directory not found.');
        }

        $linkPath = $this->path($relativeTarget);
        $parent = \dirname($linkPath);
        if (! is_dir($parent)) {
            @mkdir($parent, 0777, true);
        }

        if (@symlink($repoVendor, $linkPath)) {
            return $linkPath;
        }

        if (\DIRECTORY_SEPARATOR === '\\') {
            $dst = str_replace('/', '\\', $linkPath);
            $src = str_replace('/', '\\', $repoVendor);
            $cmd = 'cmd /d /v:off /s /c "mklink /J "' . $dst . '" "' . $src . '""';
            $proc = @proc_open(
                $cmd,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                null,
                ['bypass_shell' => true],
            );
            if (\is_resource($proc)) {
                fclose($pipes[0]);
                stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
            }
        }

        if (! is_dir($linkPath)) {
            throw new RuntimeException("Failed to link vendor/ into workspace: {$linkPath}");
        }

        return $linkPath;
    }

    public function cleanup(): void
    {
        ShadowWorkspace::deleteDirectorySafe($this->root);
    }
}
