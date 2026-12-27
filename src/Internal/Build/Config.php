<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Build;

use InvalidArgumentException;
use ReflectionClass;
use TypePHP\Extension\ExtensionInterface;
use TypePHP\Internal\Util\Config as TypePHPConfig;
use TypePHP\Lang\Build\AfterBuildHook;
use TypePHP\Lang\Internal\Formatter\FormatOptions;

/**
 * Loads and manages the `'lang'` section of `typephp.php`
 * (`paths`, `exclude`, `out_dir`, `emit_autoload`, `copy_php`, `files`, `rewrite_requires`, `hooks.after_build`).
 *
 * @phpstan-import-type FmtConfig from FormatOptions
 *
 * @phpstan-type AfterBuildHookEntry callable(list<string>, ?string): void|AfterBuildHook|class-string<AfterBuildHook>
 * @phpstan-type BuildConfig array{
 *     paths: list<string>,
 *     exclude: list<string>,
 *     out_dir: ?string,
 *     emit_autoload: bool,
 *     copy_php: bool,
 *     files: list<string>,
 *     rewrite_requires: bool,
 *     check_before_build: bool,
 *     hooks: array{after_build: list<AfterBuildHookEntry>},
 *     fmt: FmtConfig,
 *     check: array{tool: string}
 * }
 *
 * @internal
 */
final class Config
{
    /**
     * @var BuildConfig|null
     */
    private static ?array $cached = null;

    /**
     * @var list<string>
     */
    private static array $extensionPaths = [];

    /**
     * @var array<string, mixed>|null
     */
    private static ?array $manualOverrides = null;

    /**
     * @var array<string, mixed>|null
     */
    private static ?array $lastLoadedRootConfig = null;

    private static ?string $projectRootOverride = null;

    private static ?FormatOptions $cachedFormatOptions = null;

    /**
     * @var array<string, true>
     */
    private static array $explicitFmtKeys = [];

    public static function reset(): void
    {
        self::$cached = null;
        self::$extensionPaths = [];
        self::$manualOverrides = null;
        self::$lastLoadedRootConfig = null;
        self::$projectRootOverride = null;
        self::$cachedFormatOptions = null;
        self::$explicitFmtKeys = [];
    }

    public static function setProjectRoot(?string $projectRoot): void
    {
        self::$projectRootOverride = $projectRoot !== null && $projectRoot !== ''
            ? rtrim(str_replace('\\', '/', $projectRoot), '/')
            : null;
        self::$cached = null;
        self::$extensionPaths = [];
        self::$lastLoadedRootConfig = null;
        self::$cachedFormatOptions = null;
        self::$explicitFmtKeys = [];
    }

    public static function getProjectRoot(): string
    {
        return self::$projectRootOverride ?? rtrim(str_replace('\\', '/', TypePHPConfig::getProjectRoot()), '/');
    }

    /**
     * @return BuildConfig
     */
    public static function get(): array
    {
        if (self::$projectRootOverride === null) {
            $rootConfig = TypePHPConfig::get();
            if (self::$cached !== null && self::$lastLoadedRootConfig === $rootConfig) {
                return self::$cached;
            }
            self::$lastLoadedRootConfig = $rootConfig;
        } else {
            if (self::$cached !== null) {
                return self::$cached;
            }

            $rootConfig = [];
            $configFile = self::$projectRootOverride . '/typephp.php';
            if (is_file($configFile)) {
                $loaded = require $configFile;
                if (\is_array($loaded)) {
                    $rootConfig = $loaded;
                }
            }
        }

        $base = self::defaults();

        if (isset($rootConfig['exclude']) && \is_array($rootConfig['exclude'])) {
            $base = self::normalize($base, ['exclude' => $rootConfig['exclude']]);
        }

        $langSection = \is_array($rootConfig['lang'] ?? null) ? $rootConfig['lang'] : [];
        $resolved = self::normalize($base, $langSection);

        if (self::$manualOverrides !== null) {
            $resolved = self::normalize($resolved, self::$manualOverrides);
        }

        $configuredExtensions = \is_array($rootConfig['extensions'] ?? null) ? $rootConfig['extensions'] : [];
        self::$extensionPaths = self::loadExtensionLangPaths($configuredExtensions);
        $rawFmt = \is_array($langSection['fmt'] ?? null) ? $langSection['fmt'] : [];
        $explicit = [];
        foreach (['indent_size', 'use_tabs', 'max_line_length'] as $key) {
            if (\array_key_exists($key, $rawFmt) || (isset(self::$manualOverrides['fmt']) && \is_array(self::$manualOverrides['fmt']) && \array_key_exists($key, self::$manualOverrides['fmt']))) {
                $explicit[$key] = true;
            }
        }
        self::$explicitFmtKeys = $explicit;
        self::$cachedFormatOptions = null;

        return self::$cached = $resolved;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function set(array $overrides): void
    {
        $current = self::get();
        self::$manualOverrides = self::$manualOverrides !== null
            ? self::mergeOverrideArrays(self::$manualOverrides, $overrides)
            : $overrides;
        if (isset($overrides['fmt']) && \is_array($overrides['fmt'])) {
            foreach (['indent_size', 'use_tabs', 'max_line_length'] as $key) {
                if (\array_key_exists($key, $overrides['fmt'])) {
                    self::$explicitFmtKeys[$key] = true;
                }
            }
        }
        self::$cachedFormatOptions = null;
        self::$cached = self::normalize($current, $overrides);
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function mergeOverrideArrays(array $base, array $overrides): array
    {
        $merged = $base;
        foreach ($overrides as $k => $v) {
            if (($k === 'hooks' || $k === 'fmt' || $k === 'check') && \is_array($v) && isset($base[$k]) && \is_array($base[$k])) {
                $merged[$k] = [...$base[$k], ...$v];
            } else {
                $merged[$k] = $v;
            }
        }

        return $merged;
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

    public static function shouldEmitAutoload(): bool
    {
        return self::get()['emit_autoload'];
    }

    public static function shouldCopyPhp(): bool
    {
        return self::get()['copy_php'];
    }

    /**
     * @return list<string>
     */
    public static function getFiles(): array
    {
        return self::get()['files'];
    }

    public static function shouldRewriteRequires(): bool
    {
        return self::get()['rewrite_requires'];
    }

    public static function shouldCheckBeforeBuild(): bool
    {
        return self::get()['check_before_build'];
    }

    /**
     * @return list<AfterBuildHookEntry>
     */
    public static function getAfterBuildHooks(): array
    {
        return self::get()['hooks']['after_build'];
    }

    /**
     * @return FmtConfig
     */
    public static function getFmt(): array
    {
        return self::get()['fmt'];
    }

    public static function getFormatOptions(): FormatOptions
    {
        self::get();

        return self::$cachedFormatOptions ??= FormatOptions::fromConfigArray(self::get()['fmt'], self::$explicitFmtKeys);
    }

    /**
     * @return array{tool: string}
     */
    public static function getCheck(): array
    {
        return self::get()['check'];
    }

    public static function getCheckTool(): string
    {
        return self::get()['check']['tool'];
    }

    /**
     * Returns deduplicated `lang.paths` whitelists declared by registered `ExtensionInterface` classes.
     *
     * @return list<string>
     */
    public static function getExtensionPaths(): array
    {
        self::get();

        return self::$extensionPaths;
    }

    /**
     * Reads ONLY `lang.paths` from explicitly configured `ExtensionInterface` classes.
     * Extensions cannot override `lang.exclude`, `lang.out_dir`, `lang.emit_autoload`,
     * `lang.copy_php`, `lang.files`, `lang.rewrite_requires`, or `lang.hooks`.
     *
     * @param array<mixed, mixed> $configuredExtensions
     *
     * @return list<string>
     */
    private static function loadExtensionLangPaths(array $configuredExtensions): array
    {
        /** @var list<string> $paths */
        $paths = [];
        /** @var array<string, true> $seenClasses */
        $seenClasses = [];

        foreach ($configuredExtensions as $extensionClass) {
            if (! \is_string($extensionClass) || $extensionClass === '' || isset($seenClasses[$extensionClass])) {
                continue;
            }
            $seenClasses[$extensionClass] = true;

            if (! class_exists($extensionClass) || ! is_a($extensionClass, ExtensionInterface::class, allow_string: true)) {
                continue;
            }

            /** @var class-string<ExtensionInterface> $extensionClass */
            $reflection = new ReflectionClass($extensionClass);
            if (! $reflection->isInstantiable()) {
                continue;
            }

            $constructor = $reflection->getConstructor();
            if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            /** @var ExtensionInterface $instance */
            $instance = $reflection->newInstance();
            $extConfig = $instance->getConfig();
            $langSection = $extConfig['lang'] ?? null;
            if (! \is_array($langSection)) {
                continue;
            }

            $rawPaths = $langSection['paths'] ?? null;
            if (! \is_array($rawPaths)) {
                continue;
            }

            foreach ($rawPaths as $item) {
                if (\is_string($item) && trim($item) !== '') {
                    $trimmed = trim($item);
                    if (! \in_array($trimmed, $paths, true)) {
                        $paths[] = $trimmed;
                    }
                }
            }
        }

        return $paths;
    }

    /**
     * @return BuildConfig
     */
    private static function defaults(): array
    {
        return [
            'paths' => ['src/**', 'app/**'],
            'exclude' => ['vendor/**'],
            'out_dir' => 'dist',
            'emit_autoload' => true,
            'copy_php' => false,
            'files' => [],
            'rewrite_requires' => true,
            'check_before_build' => false,
            'hooks' => [
                'after_build' => [],
            ],
            'fmt' => FormatOptions::defaultConfigArray(),
            'check' => [
                'tool' => 'auto',
            ],
        ];
    }

    /**
     * @param BuildConfig $base
     * @param array<mixed, mixed> $overrides
     *
     * @return BuildConfig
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

        $emitAutoload = $base['emit_autoload'];
        if (\array_key_exists('emit_autoload', $overrides) && \is_bool($overrides['emit_autoload'])) {
            $emitAutoload = $overrides['emit_autoload'];
        }

        $copyPhp = $base['copy_php'];
        if (\array_key_exists('copy_php', $overrides) && \is_bool($overrides['copy_php'])) {
            $copyPhp = $overrides['copy_php'];
        }

        $rewriteRequires = $base['rewrite_requires'];
        if (\array_key_exists('rewrite_requires', $overrides) && \is_bool($overrides['rewrite_requires'])) {
            $rewriteRequires = $overrides['rewrite_requires'];
        }

        $checkBeforeBuild = $base['check_before_build'];
        if (\array_key_exists('check_before_build', $overrides) && \is_bool($overrides['check_before_build'])) {
            $checkBeforeBuild = $overrides['check_before_build'];
        }

        $files = $base['files'];
        if (\array_key_exists('files', $overrides) && \is_array($overrides['files'])) {
            $files = [];
            foreach ($overrides['files'] as $item) {
                if (\is_string($item) && trim($item) !== '') {
                    $normalizedFile = str_replace('\\', '/', trim($item));
                    if (! \in_array($normalizedFile, $files, true)) {
                        $files[] = $normalizedFile;
                    }
                }
            }
        }

        $afterBuild = $base['hooks']['after_build'];
        if (isset($overrides['hooks']) && \is_array($overrides['hooks'])) {
            $rawAfter = $overrides['hooks']['after_build'] ?? null;
            if (\is_array($rawAfter)) {
                $afterBuild = [];
                foreach ($rawAfter as $hook) {
                    if ($hook instanceof AfterBuildHook) {
                        $afterBuild[] = $hook;
                    } elseif (\is_string($hook)) {
                        $afterBuild[] = self::validateAfterBuildHookClass($hook);
                    } elseif (\is_callable($hook)) {
                        /** @var callable(list<string>, ?string): void $hook */
                        $afterBuild[] = $hook;
                    } else {
                        throw new InvalidArgumentException(
                            'Invalid after_build hook: expected a callable, an instance of '
                            . AfterBuildHook::class
                            . ', or a class-string implementing '
                            . AfterBuildHook::class,
                        );
                    }
                }
            }
        }

        $fmt = $base['fmt'];
        if (isset($overrides['fmt']) && \is_array($overrides['fmt'])) {
            $fmt = FormatOptions::normalizeConfigArray($fmt, $overrides['fmt']);
        }

        $check = $base['check'];
        if (isset($overrides['check']) && \is_array($overrides['check']) && \array_key_exists('tool', $overrides['check'])) {
            $rawTool = $overrides['check']['tool'];
            if ($rawTool === null) {
                $check['tool'] = 'auto';
            } elseif (\is_string($rawTool)) {
                $trimmedTool = strtolower(trim($rawTool));
                $check['tool'] = $trimmedTool !== '' ? $trimmedTool : 'auto';
            }
        }

        return [
            'paths' => $paths,
            'exclude' => $exclude,
            'out_dir' => $outDir,
            'emit_autoload' => $emitAutoload,
            'copy_php' => $copyPhp,
            'files' => $files,
            'rewrite_requires' => $rewriteRequires,
            'check_before_build' => $checkBeforeBuild,
            'hooks' => [
                'after_build' => $afterBuild,
            ],
            'fmt' => $fmt,
            'check' => $check,
        ];
    }

    /**
     * @return class-string<AfterBuildHook>
     *
     * @throws InvalidArgumentException
     */
    private static function validateAfterBuildHookClass(string $className): string
    {
        if (! class_exists($className) && ! interface_exists($className)) {
            throw new InvalidArgumentException("Invalid after_build hook '{$className}': class does not exist");
        }

        if (! is_subclass_of($className, AfterBuildHook::class)) {
            if ($className === AfterBuildHook::class) {
                throw new InvalidArgumentException("Invalid after_build hook '{$className}': class is not instantiable");
            }

            throw new InvalidArgumentException(
                "Invalid after_build hook '{$className}': class must implement " . AfterBuildHook::class,
            );
        }

        /** @var class-string<AfterBuildHook> $className */
        $reflection = new ReflectionClass($className);
        if (! $reflection->isInstantiable()) {
            throw new InvalidArgumentException("Invalid after_build hook '{$className}': class is not instantiable");
        }

        $constructor = $reflection->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            throw new InvalidArgumentException(
                "Invalid after_build hook '{$className}': constructor requires arguments; pass an instance instead",
            );
        }

        return $className;
    }
}
