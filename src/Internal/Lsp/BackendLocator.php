<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * Locates the upstream PHP LSP executable (`phpantom_lsp` by default).
 *
 * @internal
 */
final class BackendLocator
{
    /**
     * Resolves the upstream LSP command arguments, or returns `null` if no backend binary is found.
     *
     * @return list<string>|null
     */
    public static function resolve(?string $explicitOverride = null): ?array
    {
        $override = $explicitOverride;
        if ($override === null || trim($override) === '') {
            $envOverride = getenv('TPHP_LSP_BACKEND');
            if (\is_string($envOverride) && trim($envOverride) !== '') {
                $override = trim($envOverride);
            }
        }

        if ($override !== null && trim($override) !== '') {
            return self::splitCommand(trim($override));
        }

        $isWindows = \DIRECTORY_SEPARATOR === '\\';
        $binName = $isWindows ? 'phpantom_lsp.exe' : 'phpantom_lsp';

        // 1. Check PATH
        $pathEnv = getenv('PATH');
        if (\is_string($pathEnv) && $pathEnv !== '') {
            foreach (explode(\PATH_SEPARATOR, $pathEnv) as $dir) {
                $norm = rtrim(str_replace('\\', '/', trim($dir)), '/');
                if ($norm === '') {
                    continue;
                }
                $candidate = $norm . '/' . $binName;
                if (is_file($candidate)) {
                    return [$candidate];
                }
            }
        }

        // 2. Check TypePHP managed cache bin dir (`$XDG_CACHE_HOME/tphp/bin`, `~/.cache/tphp/bin`, `%LOCALAPPDATA%/tphp/bin`)
        $cacheDir = BackendInstaller::defaultInstallDir();
        if ($cacheDir !== null) {
            $cacheCandidate = $cacheDir . '/' . $binName;
            if (is_file($cacheCandidate)) {
                return [$cacheCandidate];
            }
        }

        // 3. Check standard user locations (critical for VS Code / PhpStorm GUI PATHs)
        $home = getenv('HOME');
        if (! \is_string($home) || $home === '') {
            $userProfile = getenv('USERPROFILE');
            $home = \is_string($userProfile) ? $userProfile : '';
        }

        if ($home !== '') {
            $normHome = rtrim(str_replace('\\', '/', $home), '/');
            $candidates = [
                $normHome . '/.local/bin/' . $binName,
                $normHome . '/.cache/tphp/bin/' . $binName,
                $normHome . '/.cargo/bin/' . $binName,
                '/usr/local/bin/' . $binName,
                '/opt/homebrew/bin/' . $binName,
            ];

            foreach ($candidates as $candidate) {
                if (is_file($candidate)) {
                    return [$candidate];
                }
            }

            // 4. Check VS Code PHPantom extension globalStorage recursively
            $vscodeDirs = [
                $normHome . '/.config/Code/User/globalStorage/phpantom.phpantom',
                $normHome . '/Library/Application Support/Code/User/globalStorage/phpantom.phpantom',
            ];

            if ($isWindows) {
                $appData = getenv('APPDATA');
                if (\is_string($appData) && trim($appData) !== '') {
                    $vscodeDirs[] = rtrim(str_replace('\\', '/', trim($appData)), '/') . '/Code/User/globalStorage/phpantom.phpantom';
                }
            }

            foreach ($vscodeDirs as $storageDir) {
                $found = self::findBinaryRecursive($storageDir, $binName);
                if ($found !== null) {
                    return [$found];
                }
            }
        }

        return null;
    }

    private static function findBinaryRecursive(string $directory, string $binName): ?string
    {
        if (! is_dir($directory)) {
            return null;
        }

        $direct = $directory . '/' . $binName;
        if (is_file($direct)) {
            return $direct;
        }

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $item) {
                if ($item instanceof SplFileInfo && $item->isFile() && $item->getFilename() === $binName) {
                    return str_replace('\\', '/', $item->getPathname());
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function splitCommand(string $cmd): array
    {
        /** @var list<string> $parts */
        $parts = [];
        $len = \strlen($cmd);
        $current = '';
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $cmd[$i];

            if ($inQuote !== null) {
                if ($ch === $inQuote) {
                    $inQuote = null;

                    continue;
                }
                $current .= $ch;

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;

                continue;
            }

            if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") {
                if ($current !== '') {
                    $parts[] = $current;
                    $current = '';
                }

                continue;
            }

            $current .= $ch;
        }

        if ($current !== '') {
            $parts[] = $current;
        }

        return $parts !== [] ? $parts : [$cmd];
    }
}
