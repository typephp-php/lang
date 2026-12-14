<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Build;

use TypePHP\Internal\Util\Config as TypePHPConfig;

/**
 * Loads and manages `tphp.php` configuration (`paths`, `exclude`, `out_dir`, `hooks.after_build`).
 *
 * @internal
 */
final class Config
{
    /**
     * @var array{
     *     paths: list<string>,
     *     exclude: list<string>,
     *     out_dir: ?string,
     *     hooks: array{after_build: list<callable(list<string>, ?string): void>}
     * }|null
     */
    private static ?array $cached = null;

    private static ?string $projectRootOverride = null;

    public static function reset(): void
    {
        self::$cached = null;
        self::$projectRootOverride = null;
    }

    public static function setProjectRoot(?string $projectRoot): void
    {
        self::$projectRootOverride = $projectRoot !== null && $projectRoot !== ''
            ? rtrim(str_replace('\\', '/', $projectRoot), '/')
            : null;
        self::$cached = null;
    }

    public static function getProjectRoot(): string
    {
        return self::$projectRootOverride ?? rtrim(str_replace('\\', '/', TypePHPConfig::getProjectRoot()), '/');
    }

    /**
     * @return array{
     *     paths: list<string>,
     *     exclude: list<string>,
     *     out_dir: ?string,
     *     hooks: array{after_build: list<callable(list<string>, ?string): void>}
     * }
     */
    public static function get(): array
    {
        if (self::$cached !== null) {
            return self::$cached;
        }

        $defaults = self::defaults();
        $configFile = self::getProjectRoot() . '/tphp.php';
        $userConfig = [];

        if (is_file($configFile)) {
            $loaded = require $configFile;
            if (\is_array($loaded)) {
                $userConfig = $loaded;
            }
        }

        return self::$cached = self::normalize($defaults, $userConfig);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function set(array $overrides): void
    {
        $current = self::get();
        self::$cached = self::normalize($current, $overrides);
    }

    /**
     * @return list<string>
     */
    public static function getPaths(): array
    {
        return self::get()['paths'];
    }

    /**
     * @return list<string>
     */
    public static function getExclude(): array
    {
        return self::get()['exclude'];
    }

    public static function getOutDir(): ?string
    {
        return self::get()['out_dir'];
    }

    /**
     * @return list<callable(list<string>, ?string): void>
     */
    public static function getAfterBuildHooks(): array
    {
        return self::get()['hooks']['after_build'];
    }

    /**
     * @return array{
     *     paths: list<string>,
     *     exclude: list<string>,
     *     out_dir: ?string,
     *     hooks: array{after_build: list<callable(list<string>, ?string): void>}
     * }
     */
    private static function defaults(): array
    {
        return [
            'paths' => ['src/**'],
            'exclude' => ['vendor/**'],
            'out_dir' => null,
            'hooks' => [
                'after_build' => [],
            ],
        ];
    }

    /**
     * @param array{
     *     paths: list<string>,
     *     exclude: list<string>,
     *     out_dir: ?string,
     *     hooks: array{after_build: list<callable(list<string>, ?string): void>}
     * } $base
     * @param array<mixed, mixed> $overrides
     *
     * @return array{
     *     paths: list<string>,
     *     exclude: list<string>,
     *     out_dir: ?string,
     *     hooks: array{after_build: list<callable(list<string>, ?string): void>}
     * }
     */
    private static function normalize(array $base, array $overrides): array
    {
        $paths = $base['paths'];
        if (isset($overrides['paths']) && \is_array($overrides['paths'])) {
            $paths = [];
            foreach ($overrides['paths'] as $item) {
                if (\is_string($item) && trim($item) !== '') {
                    $paths[] = trim($item);
                }
            }
        }

        $exclude = $base['exclude'];
        if (isset($overrides['exclude']) && \is_array($overrides['exclude'])) {
            $exclude = [];
            foreach ($overrides['exclude'] as $item) {
                if (\is_string($item) && trim($item) !== '') {
                    $exclude[] = trim($item);
                }
            }
        }

        $outDir = $base['out_dir'];
        if (\array_key_exists('out_dir', $overrides)) {
            $rawOut = $overrides['out_dir'];
            $outDir = (\is_string($rawOut) && trim($rawOut) !== '') ? trim($rawOut) : null;
        }

        $afterBuild = $base['hooks']['after_build'];
        if (isset($overrides['hooks']) && \is_array($overrides['hooks'])) {
            $rawAfter = $overrides['hooks']['after_build'] ?? null;
            if (\is_array($rawAfter)) {
                $afterBuild = [];
                foreach ($rawAfter as $hook) {
                    if (\is_callable($hook)) {
                        /** @var callable(list<string>, ?string): void $hook */
                        $afterBuild[] = $hook;
                    }
                }
            }
        }

        return [
            'paths' => $paths,
            'exclude' => $exclude,
            'out_dir' => $outDir,
            'hooks' => [
                'after_build' => $afterBuild,
            ],
        ];
    }
}
