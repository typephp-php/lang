<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Check;

/**
 * Contract for plugging static analyzers (PHPStan, Psalm, Mago, ...) into `ShadowChecker`.
 *
 * @phpstan-type CheckDiagnostic array{
 *     file: string,
 *     line: int,
 *     column: int,
 *     severity: 'error'|'warning',
 *     code: string,
 *     source: string,
 *     message: string
 * }
 *
 * @internal
 */
interface AnalyzerAdapter
{
    public function name(): string;

    public function installHint(): string;

    /**
     * Whether this analyzer requires a configuration file even when explicit CLI paths are supplied.
     */
    public function requiresConfig(): bool;

    /**
     * @param list<string> $extraArgs Raw pass-through CLI flags after `--`
     */
    public function hasConfig(string $projectRoot, array $extraArgs = []): bool;

    public function missingConfigHint(string $suggestedPath): string;

    public function detectBinary(string $projectRoot): ?string;

    /**
     * Builds the `proc_open` argument vector executed with `cwd = $shadowRoot`.
     *
     * @param list<string> $paths Shadow-relative paths to check (empty to use analyzer config)
     * @param list<string> $extraArgs Raw pass-through CLI flags after `--`
     *
     * @return list<string>
     */
    public function buildCommand(string $binary, array $paths, array $extraArgs): array;

    /**
     * Parses raw analyzer process output into normalized diagnostics.
     *
     * @return array{ok: bool, diagnostics: list<CheckDiagnostic>, error: ?string}
     */
    public function parseOutput(string $stdout, string $stderr, int $exitCode): array;

    /**
     * Allows an analyzer adapter to rewrite mirrored shadow config files (e.g. `.tphp` -> `.php`
     * paths inside NEON or XML baselines) without modifying the user's real config files on disk.
     */
    public function prepareConfigContent(string $relativePath, string $content): string;

    /**
     * Returns additional project files (e.g. custom configs, XML baselines, stubs) that must be
     * mirrored into the shadow workspace and passed through `prepareConfigContent()`.
     *
     * @param list<string> $extraArgs Raw pass-through CLI flags after `--`
     *
     * @return list<string>
     */
    public function extraShadowFiles(string $projectRoot, array $extraArgs = []): array;

    /**
     * Returns configured analysis target paths (e.g. from `phpstan.neon` `parameters.paths`
     * or `psalm.xml` `<projectFiles>`) for display when no explicit CLI paths were passed.
     *
     * @param list<string> $extraArgs Raw pass-through CLI flags after `--`
     *
     * @return list<string>
     */
    public function configuredPaths(string $projectRoot, array $extraArgs = []): array;

    /**
     * Returns cache directories used by this analyzer (e.g. `psalm.xml` `cacheDirectory`
     * or `phpstan.neon` `parameters.tmpDir`) that must survive shadow orphan pruning
     * and be excluded from project file scanning.
     *
     * @param list<string> $extraArgs Raw pass-through CLI flags after `--`
     *
     * @return list<string>
     */
    public function preservedShadowDirs(string $projectRoot, array $extraArgs = []): array;

    /**
     * Whether an invocation with `$extraArgs` is read-only and eligible for whole-workspace
     * result caching (returns false for baseline writes, `--alter`, cache clears, debug/profile flags).
     *
     * @param list<string> $extraArgs Raw pass-through CLI flags after `--`
     */
    public function isCacheableInvocation(array $extraArgs): bool;
}
