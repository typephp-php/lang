<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Build;

use TypePHP\Internal\Util\PathMatcher;

/**
 * Audits `composer.json`, `typephp.php`, and build outputs for issues that would break
 * production execution once `typephp/lang` is uninstalled (`composer install --no-dev`).
 *
 * @phpstan-type BuildDiagnostic array{
 *     severity: 'warning'|'error',
 *     code: string,
 *     file: string,
 *     line: int,
 *     message: string
 * }
 *
 * @internal
 */
final class BuildAuditor
{
    private const LIFECYCLE_SCRIPTS = [
        'post-install-cmd',
        'post-update-cmd',
        'post-autoload-dump',
    ];

    /**
     * @param list<string> $langFiles
     * @param list<string> $extensionPaths
     * @param array<string, string> $compiledSourceMap Canonical `.tphp` source path => output `.php` path
     * @param list<string> $copiedSourceFiles Canonical source `.php` paths mirrored via `copy_php`
     * @param list<string> $overwrittenUnmarked Side-by-side `.php` targets overwritten without `@tphp-generated`
     *
     * @return list<BuildDiagnostic>
     */
    public static function audit(
        string $projectRoot,
        ?string $resolvedOutDir,
        bool $emitAutoload,
        bool $copyPhp,
        array $langFiles,
        array $extensionPaths,
        array $compiledSourceMap,
        array $copiedSourceFiles,
        array $overwrittenUnmarked,
    ): array {
        /** @var list<BuildDiagnostic> $diagnostics */
        $diagnostics = [];

        $normRoot = self::canonicalizePath($projectRoot);
        $composerFile = $normRoot . '/composer.json';
        $composer = self::readJsonFile($composerFile);

        foreach ($overwrittenUnmarked as $targetPhp) {
            $diagnostics[] = [
                'severity' => 'warning',
                'code' => 'overwritten_unmarked_php',
                'file' => $targetPhp,
                'line' => 0,
                'message' => "Overwrote '{$targetPhp}', which did not contain the " . Builder::GENERATED_MARKER . ' marker.',
            ];
        }

        foreach ($langFiles as $entry) {
            $abs = self::resolveProjectFile($entry, $normRoot);
            if (! is_file($abs)) {
                $diagnostics[] = [
                    'severity' => 'error',
                    'code' => 'missing_lang_file',
                    'file' => $normRoot . '/typephp.php',
                    'line' => 0,
                    'message' => "Configured lang.files entry '{$entry}' does not exist.",
                ];

                continue;
            }

            if (str_ends_with(strtolower($abs), '.tphp')) {
                $canonicalSrc = self::canonicalizePath($abs);
                if (! isset($compiledSourceMap[$canonicalSrc])) {
                    $diagnostics[] = [
                        'severity' => 'error',
                        'code' => 'uncompiled_lang_file',
                        'file' => $normRoot . '/typephp.php',
                        'line' => 0,
                        'message' => "Configured lang.files entry '{$entry}' is not included in lang.paths (or is excluded), so it will not be compiled for production.",
                    ];
                }
            }
        }

        if ($resolvedOutDir === null && $extensionPaths !== []) {
            foreach ($extensionPaths as $extPattern) {
                $normPattern = strtolower(str_replace('\\', '/', $extPattern));
                if (str_contains($normPattern, 'vendor/')) {
                    $diagnostics[] = [
                        'severity' => 'warning',
                        'code' => 'vendor_extension_side_by_side',
                        'file' => $normRoot . '/typephp.php',
                        'line' => 0,
                        'message' => "Extension lang.paths compiles .tphp files inside vendor/ ('{$extPattern}'). A fresh `composer install --no-dev` will remove generated .php files there; library authors should publish pre-compiled .php files (or use an isolated out_dir with emit_autoload).",
                    ];

                    break;
                }
            }
        }

        if ($composer !== null) {
            $autoloadSection = \is_array($composer['autoload'] ?? null) ? $composer['autoload'] : [];
            $autoloadFiles = \is_array($autoloadSection['files'] ?? null) ? $autoloadSection['files'] : [];
            /** @var array<string, true> $copiedSourceSet */
            $copiedSourceSet = [];
            foreach ($copiedSourceFiles as $copiedSrc) {
                $copiedSourceSet[self::canonicalizePath($copiedSrc)] = true;
            }

            foreach ($autoloadFiles as $fileEntry) {
                if (! \is_string($fileEntry) || trim($fileEntry) === '') {
                    continue;
                }

                $trimmedEntry = str_replace('\\', '/', trim($fileEntry));
                $lowerEntry = strtolower($trimmedEntry);

                if (str_ends_with($lowerEntry, '.tphp')) {
                    $diagnostics[] = [
                        'severity' => 'error',
                        'code' => 'composer_autoload_tphp_file',
                        'file' => $composerFile,
                        'line' => 0,
                        'message' => "composer.json autoload.files contains '{$trimmedEntry}', which PHP cannot load once `typephp/lang` is uninstalled. Move it to lang.files in typephp.php and run `tphp build --init-bridge`.",
                    ];

                    continue;
                }

                if ($resolvedOutDir !== null && $copyPhp && str_ends_with($lowerEntry, '.php')) {
                    $canonicalEntry = self::canonicalizePath(self::resolveProjectFile($trimmedEntry, $normRoot));
                    if (isset($copiedSourceSet[$canonicalEntry])) {
                        $diagnostics[] = [
                            'severity' => 'error',
                            'code' => 'duplicate_copy_php_autoload_file',
                            'file' => $composerFile,
                            'line' => 0,
                            'message' => "composer.json autoload.files loads '{$trimmedEntry}', which is also copied into out_dir by copy_php; requiring the copied path via __DIR__ causes a redeclaration error.",
                        ];
                    }
                }
            }

            if ($resolvedOutDir !== null && ! $emitAutoload) {
                $canonicalOutDir = self::canonicalizePath($resolvedOutDir);
                $outRel = AutoloadGenerator::relativePath($normRoot, $canonicalOutDir);
                $outLabel = $outRel ?? $canonicalOutDir;

                if (! self::hasPsr4MappingForOutDir($autoloadSection, $normRoot, $canonicalOutDir)) {
                    $diagnostics[] = [
                        'severity' => 'warning',
                        'code' => 'out_dir_without_autoload',
                        'file' => $composerFile,
                        'line' => 0,
                        'message' => "Isolated out_dir '{$outLabel}' has emit_autoload disabled and no composer.json autoload.psr-4 entry points into it. Enable emit_autoload (with `tphp build --init-bridge`) or configure a PSR-4 fallback path.",
                    ];
                }
            }

            $scripts = \is_array($composer['scripts'] ?? null) ? $composer['scripts'] : [];
            foreach (self::LIFECYCLE_SCRIPTS as $hookName) {
                $rawHook = $scripts[$hookName] ?? null;
                /** @var list<string> $commands */
                $commands = [];
                if (\is_string($rawHook)) {
                    $commands[] = $rawHook;
                } elseif (\is_array($rawHook)) {
                    foreach ($rawHook as $item) {
                        if (\is_string($item)) {
                            $commands[] = $item;
                        }
                    }
                }

                foreach ($commands as $cmd) {
                    if (self::referencesTphpBinary($cmd) && ! self::isGuardedScript($cmd)) {
                        $diagnostics[] = [
                            'severity' => 'warning',
                            'code' => 'composer_script_tphp',
                            'file' => $composerFile,
                            'line' => 0,
                            'message' => "composer.json scripts.{$hookName} runs '{$cmd}' without a guard, which will fail during `composer install --no-dev` when `typephp/lang` is absent.",
                        ];
                    }
                }
            }

            $require = \is_array($composer['require'] ?? null) ? $composer['require'] : [];
            if ($resolvedOutDir !== null && \array_key_exists('typephp/typephp', $require)) {
                $typephpConfigFile = $normRoot . '/typephp.php';
                $canonicalOutDir = self::canonicalizePath($resolvedOutDir);
                $outRel = AutoloadGenerator::relativePath($normRoot, $canonicalOutDir);
                $outLabel = $outRel ?? $canonicalOutDir;

                $includes = ['src/**', 'app/**', 'tests/**'];
                $excludes = ['vendor/**'];

                if (is_file($typephpConfigFile)) {
                    $loaded = @include $typephpConfigFile;
                    if (\is_array($loaded)) {
                        if (isset($loaded['include']) && \is_array($loaded['include'])) {
                            $includes = self::filterStrings($loaded['include']);
                        }
                        if (isset($loaded['exclude']) && \is_array($loaded['exclude'])) {
                            $excludes = self::filterStrings($loaded['exclude']);
                        }
                    }
                }

                $probeFile = $canonicalOutDir . '/__tphp_probe__.php';
                if (! PathMatcher::isPathIncluded($probeFile, $includes, $excludes, '', $normRoot)) {
                    $diagnostics[] = [
                        'severity' => 'warning',
                        'code' => 'typephp_include_missing_out_dir',
                        'file' => $typephpConfigFile,
                        'line' => 0,
                        'message' => "typephp/typephp is in composer.json require, but typephp.php 'include' does not cover '{$outLabel}/**'. Add '{$outLabel}/**' so runtime checks remain active on compiled output.",
                    ];
                }
            }
        }

        return $diagnostics;
    }

    /**
     * Checks whether `$bridgePath` is already referenced under `composer.json` `autoload.files`.
     */
    public static function isBridgeRegisteredInComposer(string $projectRoot, string $bridgePath): bool
    {
        $normRoot = self::canonicalizePath($projectRoot);
        $composer = self::readJsonFile($normRoot . '/composer.json');
        if ($composer === null) {
            return false;
        }

        $autoload = \is_array($composer['autoload'] ?? null) ? $composer['autoload'] : [];
        $files = \is_array($autoload['files'] ?? null) ? $autoload['files'] : [];
        $targetCanonical = self::canonicalizePath($bridgePath);

        foreach ($files as $entry) {
            if (! \is_string($entry) || trim($entry) === '') {
                continue;
            }
            $entryCanonical = self::canonicalizePath(self::resolveProjectFile($entry, $normRoot));
            if ($entryCanonical === $targetCanonical) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed, mixed> $autoloadSection
     */
    private static function hasPsr4MappingForOutDir(
        array $autoloadSection,
        string $normRoot,
        string $canonicalOutDir,
    ): bool {
        $psr4 = \is_array($autoloadSection['psr-4'] ?? null) ? $autoloadSection['psr-4'] : [];

        foreach ($psr4 as $dirs) {
            /** @var list<string> $dirList */
            $dirList = [];
            if (\is_string($dirs)) {
                $dirList[] = $dirs;
            } elseif (\is_array($dirs)) {
                $dirList = self::filterStrings($dirs);
            }

            foreach ($dirList as $dir) {
                $abs = self::canonicalizePath(self::resolveProjectFile($dir, $normRoot));
                if ($abs === $canonicalOutDir || str_starts_with($abs, $canonicalOutDir . '/')) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function referencesTphpBinary(string $cmd): bool
    {
        $norm = str_replace(['\\', "\t", "\r", "\n"], ['/', ' ', ' ', ' '], trim($cmd));
        $lower = strtolower($norm);

        if (str_contains($lower, 'vendor/bin/tphp') || str_contains($lower, 'bin/tphp')) {
            return true;
        }

        if ($lower === 'tphp' || str_starts_with($lower, 'tphp ')) {
            return true;
        }

        foreach (['&& ', '; ', '| '] as $sep) {
            if (str_contains($lower, $sep . 'tphp ') || str_ends_with($lower, $sep . 'tphp')) {
                return true;
            }
        }

        return false;
    }

    private static function isGuardedScript(string $cmd): bool
    {
        $lower = strtolower($cmd);

        return str_contains($lower, 'if ')
            || str_contains($lower, 'test -')
            || str_contains($lower, '[ -')
            || str_contains($lower, 'is_file')
            || str_contains($lower, 'file_exists')
            || str_contains($lower, '|| true')
            || str_contains($lower, 'exit 0')
            || str_contains($lower, '2>/dev/null')
            || str_contains($lower, 'command -v');
    }

    /**
     * @param array<mixed, mixed> $items
     *
     * @return list<string>
     */
    private static function filterStrings(array $items): array
    {
        /** @var list<string> $out */
        $out = [];
        foreach ($items as $item) {
            if (\is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return $out;
    }

    /**
     * @return array<mixed, mixed>|null
     */
    private static function readJsonFile(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (! \is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return \is_array($decoded) ? $decoded : null;
    }

    private static function resolveProjectFile(string $entry, string $normRoot): string
    {
        $norm = rtrim(str_replace('\\', '/', trim($entry)), '/');
        if (self::isAbsolutePath($norm)) {
            return $norm;
        }

        return $normRoot . '/' . ltrim($norm, '/');
    }

    private static function isAbsolutePath(string $path): bool
    {
        if (str_starts_with($path, '/')) {
            return true;
        }

        return \strlen($path) >= 3
            && ctype_alpha($path[0])
            && $path[1] === ':'
            && $path[2] === '/';
    }

    private static function canonicalizePath(string $path): string
    {
        $real = realpath($path);
        $norm = str_replace('\\', '/', $real !== false ? $real : $path);

        if ($norm === '/') {
            return '/';
        }

        $trimmed = rtrim($norm, '/');

        return $trimmed !== '' ? $trimmed : '/';
    }
}
