<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

/**
 * Installs a cross-platform `tphp` (and `tphp.bat` on Windows) launcher shim into a
 * user-writable directory on the system PATH so `tphp <script.tphp>` works without `vendor/bin/`.
 *
 * @internal
 */
final class ShimInstaller
{
    private static bool $attempted = false;

    public static function ensureInstalled(): void
    {
        if (self::$attempted) {
            return;
        }
        self::$attempted = true;

        self::install();
    }

    /**
     * Entrypoint for Composer `post-autoload-dump` / `post-install-cmd` scripts.
     */
    public static function installFromComposer(): void
    {
        self::install();
    }

    /**
     * Installs the `tphp` shim into all suitable user-writable PATH directories.
     *
     * @return list<string> Installed shim file paths
     */
    public static function install(?string $binSourcePath = null): array
    {
        if (filter_var(getenv('TPHP_NO_SHIM'), \FILTER_VALIDATE_BOOLEAN)) {
            return [];
        }

        $realBin = realpath($binSourcePath ?? (__DIR__ . '/../../../bin/tphp'));
        if ($realBin === false || ! is_file($realBin)) {
            return [];
        }

        $normalizedBin = str_replace('\\', '/', $realBin);
        @chmod($realBin, 0755);

        $repoRoot = \dirname($normalizedBin, 2);
        $localVendorBinShim = $repoRoot . '/vendor/bin/tphp';
        if (is_file($repoRoot . '/bin/tphp') && is_file($localVendorBinShim) && ! is_link($localVendorBinShim)) {
            @unlink($localVendorBinShim);
        }

        $isWindows = \DIRECTORY_SEPARATOR === '\\';
        $targetDirs = self::resolveCandidateBinDirs($isWindows, $repoRoot);
        /** @var list<string> $installed */
        $installed = [];

        $unixShim = self::buildUnixShim($normalizedBin);
        $windowsBat = self::buildWindowsBatShim();

        foreach ($targetDirs as $dir) {
            if (! is_dir($dir) && ! @mkdir($dir, 0755, true)) {
                continue;
            }
            if (! is_writable($dir)) {
                continue;
            }

            $unixTarget = rtrim(str_replace('\\', '/', $dir), '/') . '/tphp';
            if ($unixTarget !== $normalizedBin) {
                if (@file_put_contents($unixTarget, $unixShim) !== false) {
                    @chmod($unixTarget, 0755);
                    $installed[] = $unixTarget;
                }
            }

            if ($isWindows) {
                $batTarget = rtrim(str_replace('\\', '/', $dir), '/') . '/tphp.bat';
                if (@file_put_contents($batTarget, $windowsBat) !== false) {
                    $installed[] = $batTarget;
                }
            }
        }

        if (! $isWindows) {
            self::ensureUnixLocalBinInShellRc();
        }

        return $installed;
    }

    /**
     * @return list<string>
     */
    private static function resolveCandidateBinDirs(bool $isWindows, string $repoRoot): array
    {
        $home = getenv('HOME');
        if (! \is_string($home) || $home === '') {
            $userProfile = getenv('USERPROFILE');
            $home = \is_string($userProfile) ? $userProfile : '';
        }
        $normHome = $home !== '' ? rtrim(str_replace('\\', '/', $home), '/') : '';

        $pathEnv = getenv('PATH');
        $pathEntries = \is_string($pathEnv) && $pathEnv !== ''
            ? explode(\PATH_SEPARATOR, $pathEnv)
            : [];

        $cwd = getcwd();
        $normCwd = $cwd !== false ? rtrim(str_replace('\\', '/', $cwd), '/') : '';

        /** @var list<string> $candidates */
        $candidates = [];

        foreach ($pathEntries as $entry) {
            $norm = rtrim(str_replace('\\', '/', trim($entry)), '/');
            if ($norm === '' || str_contains($norm, '/node_modules/') || str_starts_with($norm, '/snap/')) {
                continue;
            }

            if (
                ($normCwd !== '' && str_starts_with($norm, $normCwd . '/'))
                || str_starts_with($norm, $repoRoot . '/')
                || (
                    str_ends_with($norm, '/vendor/bin')
                    && ! str_contains($norm, '/.config/composer/')
                    && ! str_contains($norm, '/.composer/')
                    && ! str_contains(strtolower($norm), '/composer/vendor/bin')
                )
            ) {
                continue;
            }

            if ($normHome !== '' && str_starts_with($norm, $normHome . '/') && is_dir($norm) && is_writable($norm)) {
                if (! \in_array($norm, $candidates, true)) {
                    $candidates[] = $norm;
                }
            }
        }

        if ($isWindows) {
            $appData = getenv('APPDATA');
            if (\is_string($appData) && $appData !== '') {
                $composerWinBin = rtrim(str_replace('\\', '/', $appData), '/') . '/Composer/vendor/bin';
                if (! \in_array($composerWinBin, $candidates, true)) {
                    $candidates[] = $composerWinBin;
                }
            }
            if ($normHome !== '') {
                $winLocalBin = $normHome . '/.local/bin';
                if (! \in_array($winLocalBin, $candidates, true)) {
                    $candidates[] = $winLocalBin;
                }
            }
        } elseif ($normHome !== '') {
            $unixDefaults = [
                $normHome . '/.local/bin',
                $normHome . '/.config/composer/vendor/bin',
                $normHome . '/.composer/vendor/bin',
            ];

            foreach ($unixDefaults as $defDir) {
                if (! \in_array($defDir, $candidates, true) && (is_dir($defDir) || $defDir === $normHome . '/.local/bin')) {
                    $candidates[] = $defDir;
                }
            }
        }

        return $candidates;
    }

    private static function buildUnixShim(string $fallbackBinPath): string
    {
        $escapedFallback = var_export($fallbackBinPath, true);

        return <<<PHP
#!/usr/bin/env php
<?php

declare(strict_types=1);

\$self = realpath(__FILE__) ?: __FILE__;
\$cwd = getcwd();

if (\$cwd !== false) {
    foreach ([\$cwd . '/bin/tphp', \$cwd . '/vendor/bin/tphp'] as \$candidate) {
        if (is_file(\$candidate)) {
            \$realCandidate = realpath(\$candidate) ?: \$candidate;
            if (\$realCandidate !== \$self && ! str_contains((string) @file_get_contents(\$realCandidate), 'TYPEPHP_GLOBAL_SHIM')) {
                require \$realCandidate;
                exit(0);
            }
        }
    }
}

// TYPEPHP_GLOBAL_SHIM
\$fallback = {$escapedFallback};
if (is_file(\$fallback) && (realpath(\$fallback) ?: \$fallback) !== \$self) {
    require \$fallback;
    exit(0);
}

fwrite(\STDERR, "Error: Could not locate tphp binary.\\n");
exit(1);
PHP;
    }

    private static function buildWindowsBatShim(): string
    {
        return "@ECHO OFF\r\nphp \"%~dp0tphp\" %*\r\n";
    }

    private static function ensureUnixLocalBinInShellRc(): void
    {
        if (
            filter_var(getenv('TPHP_NO_SHIM'), \FILTER_VALIDATE_BOOLEAN)
            || filter_var(getenv('CI'), \FILTER_VALIDATE_BOOLEAN)
        ) {
            return;
        }

        $home = getenv('HOME');
        if (! \is_string($home) || $home === '') {
            return;
        }

        $normHome = rtrim(str_replace('\\', '/', $home), '/');
        $localBin = $normHome . '/.local/bin';
        $pathEnv = (string) getenv('PATH');

        if (str_contains($pathEnv, $localBin)) {
            return;
        }

        $exportLine = 'export PATH="$HOME/.local/bin:$PATH"';
        foreach (['.bashrc', '.zshrc'] as $rcName) {
            $rcFile = $normHome . '/' . $rcName;
            if (! is_file($rcFile) || ! is_writable($rcFile)) {
                continue;
            }
            $contents = @file_get_contents($rcFile);
            if ($contents !== false && ! str_contains($contents, '.local/bin')) {
                @file_put_contents($rcFile, rtrim($contents, "\r\n") . "\n\n# Added by TypePHP Lang (tphp)\n" . $exportLine . "\n");
            }
        }
    }
}
