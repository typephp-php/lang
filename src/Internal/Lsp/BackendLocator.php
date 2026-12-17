<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Lsp;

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

        // 2. Check standard user locations (critical for VS Code / PhpStorm GUI PATHs)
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

            // 3. Check VS Code PHPantom extension globalStorage if installed
            $vscodePatterns = [
                $normHome . '/.config/Code/User/globalStorage/phpantom.phpantom/**/' . $binName,
                $normHome . '/.config/Code/User/globalStorage/phpantom.phpantom/' . $binName,
                $normHome . '/Library/Application Support/Code/User/globalStorage/phpantom.phpantom/' . $binName,
            ];

            foreach ($vscodePatterns as $pattern) {
                $matches = glob($pattern);
                if (\is_array($matches)) {
                    foreach ($matches as $match) {
                        if (is_file($match)) {
                            return [$match];
                        }
                    }
                }
            }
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
