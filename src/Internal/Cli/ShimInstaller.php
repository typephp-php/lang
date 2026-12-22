<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Cli;

/**
 * Installs and idempotently uninstalls a cross-platform `tphp` (and `tphp.bat` on Windows)
 * launcher shim into a user-writable directory on the system PATH so `tphp <script.tphp>`
 * works without `vendor/bin/`.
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
     * Idempotently installs the `tphp` shim into suitable user-writable PATH directories
     * without mutating shell rc files or project `vendor/bin/` files.
     *
     * @return list<string> Installed shim file paths
     */
    public static function install(?string $binSourcePath = null, bool $ignoreEnvOptOut = false): array
    {
        return array_column(self::installWithDetails($binSourcePath, $ignoreEnvOptOut), 'path');
    }

    /**
     * Idempotently installs the `tphp` shim and reports per-file status and PATH availability.
     *
     * @return list<array{path: string, status: 'created'|'updated'|'unchanged', on_path: bool}>
     */
    public static function installWithDetails(?string $binSourcePath = null, bool $ignoreEnvOptOut = false): array
    {
        if (! $ignoreEnvOptOut && filter_var(getenv('TPHP_NO_SHIM'), \FILTER_VALIDATE_BOOLEAN)) {
            return [];
        }

        $realBin = realpath($binSourcePath ?? (__DIR__ . '/../../../bin/tphp'));
        if ($realBin === false || ! is_file($realBin)) {
            return [];
        }

        $normalizedBin = str_replace('\\', '/', $realBin);
        if (\DIRECTORY_SEPARATOR !== '\\' && ! is_executable($realBin)) {
            @chmod($realBin, 0755);
        }

        $repoRoot = \dirname($normalizedBin, 2);
        $isWindows = \DIRECTORY_SEPARATOR === '\\';
        $targetDirs = self::resolveCandidateBinDirs($isWindows, $repoRoot, includeExtraHomeDirs: false);
        /** @var list<array{path: string, status: 'created'|'updated'|'unchanged', on_path: bool}> $installed */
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

            $normDir = rtrim(str_replace('\\', '/', $dir), '/');
            $onPath = self::isDirOnPath($normDir);
            $unixTarget = $normDir . '/tphp';

            if ($unixTarget !== $normalizedBin && ! is_link($unixTarget)) {
                $status = self::writeIdempotentStatus($unixTarget, $unixShim, executable: ! $isWindows);
                if ($status !== null) {
                    $installed[] = [
                        'path' => $unixTarget,
                        'status' => $status,
                        'on_path' => $onPath,
                    ];
                }
            }

            if ($isWindows) {
                $batTarget = $normDir . '/tphp.bat';
                if (! is_link($batTarget)) {
                    $batStatus = self::writeIdempotentStatus($batTarget, $windowsBat, executable: false);
                    if ($batStatus !== null) {
                        $installed[] = [
                            'path' => $batTarget,
                            'status' => $batStatus,
                            'on_path' => $onPath,
                        ];
                    }
                }
            }
        }

        return $installed;
    }

    public static function isDirOnPath(string $directory): bool
    {
        $pathEnv = getenv('PATH');
        if (! \is_string($pathEnv) || $pathEnv === '') {
            return false;
        }

        $isWindows = \DIRECTORY_SEPARATOR === '\\';
        $realTarget = realpath($directory);
        $normTarget = rtrim(str_replace('\\', '/', $realTarget !== false ? $realTarget : $directory), '/');
        $cmpTarget = $isWindows ? strtolower($normTarget) : $normTarget;

        foreach (explode(\PATH_SEPARATOR, $pathEnv) as $entry) {
            $trimmed = trim($entry);
            if ($trimmed === '') {
                continue;
            }

            $realEntry = realpath($trimmed);
            $normEntry = rtrim(str_replace('\\', '/', $realEntry !== false ? $realEntry : $trimmed), '/');
            $cmpEntry = $isWindows ? strtolower($normEntry) : $normEntry;

            if ($cmpEntry === $cmpTarget) {
                return true;
            }
        }

        return false;
    }

    /**
     * Idempotently removes globally installed `tphp` (and `tphp.bat`) shims created by
     * `ShimInstaller`, leaving non-shim binaries, symlinks, shell rc files, and project
     * `bin/tphp` / `vendor/bin/tphp` untouched.
     *
     * @param list<string>|null $extraDirs Additional directories to inspect
     *
     * @return list<string> Removed shim file paths
     */
    public static function uninstall(?string $binSourcePath = null, ?array $extraDirs = null): array
    {
        $realBin = realpath($binSourcePath ?? (__DIR__ . '/../../../bin/tphp'));
        $normalizedBin = ($realBin !== false && is_file($realBin))
            ? str_replace('\\', '/', $realBin)
            : null;
        $repoRoot = $normalizedBin !== null ? \dirname($normalizedBin, 2) : '';
        $isWindows = \DIRECTORY_SEPARATOR === '\\';

        $targetDirs = self::resolveCandidateBinDirs($isWindows, $repoRoot, includeExtraHomeDirs: true);
        if ($extraDirs !== null) {
            foreach ($extraDirs as $dir) {
                $norm = rtrim(str_replace('\\', '/', trim($dir)), '/');
                if ($norm !== '' && ! \in_array($norm, $targetDirs, true)) {
                    $targetDirs[] = $norm;
                }
            }
        }

        $expectedWinBat = self::buildWindowsBatShim();
        /** @var list<string> $removed */
        $removed = [];

        foreach ($targetDirs as $dir) {
            if (! is_dir($dir)) {
                continue;
            }

            $normDir = rtrim(str_replace('\\', '/', $dir), '/');
            $unixTarget = $normDir . '/tphp';
            $unixRemoved = false;

            if (
                $unixTarget !== $normalizedBin
                && ! is_link($unixTarget)
                && is_file($unixTarget)
                && self::isManagedUnixShim($unixTarget)
                && @unlink($unixTarget)
            ) {
                $removed[] = $unixTarget;
                $unixRemoved = true;
            }

            $batTarget = $normDir . '/tphp.bat';
            if (
                ! is_link($batTarget)
                && is_file($batTarget)
                && @file_get_contents($batTarget) === $expectedWinBat
                && ($unixRemoved || ! file_exists($unixTarget))
                && @unlink($batTarget)
            ) {
                $removed[] = $batTarget;
            }
        }

        return $removed;
    }

    private static function isManagedUnixShim(string $path): bool
    {
        $contents = @file_get_contents($path);

        return \is_string($contents) && str_contains($contents, 'TYPEPHP_GLOBAL_SHIM');
    }

    /**
     * Writes `$contents` to `$target` only if missing or changed, returning the write outcome.
     *
     * @return 'created'|'updated'|'unchanged'|null
     */
    private static function writeIdempotentStatus(string $target, string $contents, bool $executable): ?string
    {
        if (is_file($target)) {
            if (@file_get_contents($target) === $contents) {
                if ($executable && ! is_executable($target)) {
                    @chmod($target, 0755);
                }

                return 'unchanged';
            }

            if (@file_put_contents($target, $contents) === false) {
                return null;
            }

            if ($executable) {
                @chmod($target, 0755);
            }

            return 'updated';
        }

        if (@file_put_contents($target, $contents) === false) {
            return null;
        }

        if ($executable) {
            @chmod($target, 0755);
        }

        return 'created';
    }

    /**
     * @return list<string>
     */
    private static function resolveCandidateBinDirs(
        bool $isWindows,
        string $repoRoot,
        bool $includeExtraHomeDirs = false,
    ): array {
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
                || ($repoRoot !== '' && str_starts_with($norm, $repoRoot . '/'))
                || (
                    str_ends_with($norm, '/vendor/bin')
                    && ! str_contains($norm, '/.config/composer/')
                    && ! str_contains($norm, '/.composer/')
                    && ! str_contains(strtolower($norm), '/composer/vendor/bin')
                )
            ) {
                continue;
            }

            $isInsideHome = $normHome !== '' && (
                $isWindows
                    ? str_starts_with(strtolower($norm), strtolower($normHome) . '/')
                    : str_starts_with($norm, $normHome . '/')
            );

            if ($isInsideHome && is_dir($norm) && is_writable($norm)) {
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
            if ($includeExtraHomeDirs) {
                $unixDefaults[] = $normHome . '/bin';
            }

            foreach ($unixDefaults as $defDir) {
                $shouldInclude = is_dir($defDir) || (! $includeExtraHomeDirs && $defDir === $normHome . '/.local/bin');
                if (! \in_array($defDir, $candidates, true) && $shouldInclude) {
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
}
