<?php

declare(strict_types=1);

namespace TypePHP\Lang;

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config as TypePHPConfig;
use TypePHP\Lang\Build\AfterBuildHook;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Formatter\FormatOptions;
use TypePHP\Lang\Internal\Language\FeatureRegistry;
use TypePHP\Lang\Internal\Lsp\CompletionEnricher;
use TypePHP\Lang\Internal\Lsp\ComposerProjectIndex;
use TypePHP\Lang\Internal\Lsp\DefinitionEnricher;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Lsp\HoverEnricher;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\TypePHP;

/**
 * Public facade for `typephp/lang` (`.tphp`).
 */
final class Lang
{
    private static bool $locatorRegistered = false;

    private static bool $disabledByPreprocessorOnly = false;

    /**
     * Registers `.tphp` autoloading, preprocessor, class locator, and internal path exclusion,
     * then boots TypePHP's stream wrapper (idempotent).
     */
    public static function boot(): void
    {
        self::$disabledByPreprocessorOnly = false;
        self::registerRuntimeHooks();
        TypePHP::boot();
    }

    /**
     * Registers `.tphp` autoloading and Phase 1 transpilation only (disabling Phase 2 instrumentation
     * and violation shutdown handlers in the current process).
     *
     * Used by parallel test coordinator parent processes (`pest --parallel`, `paratest`) so
     * `*Test.tphp` files can be discovered cleanly while worker processes run full Phase 1 + Phase 2.
     */
    public static function bootPreprocessorOnly(): void
    {
        self::$disabledByPreprocessorOnly = TypePHPConfig::isEnabled();
        TypePHP::setConfig(['enabled' => false]);
        self::registerRuntimeHooks();
        StreamWrapper::register(TypePHP::getConfig());
    }

    /**
     * Restores TypePHP instrumentation before explicit CLI cache warm-ups when
     * `bootPreprocessorOnly()` previously disabled it due to `auto_boot => false`.
     *
     * @internal
     */
    public static function restoreEnabledForCacheWarm(): void
    {
        if (self::$disabledByPreprocessorOnly) {
            self::$disabledByPreprocessorOnly = false;
            TypePHP::setConfig(['enabled' => true]);
            self::boot();

            return;
        }

        self::registerRuntimeHooks();
    }

    /**
     * Determines the bootstrap mode for the current PHP process:
     * - `'skip'` for static-analysis, formatting, and packaging CLI tools.
     * - `'preprocessor'` for parallel test coordinator parent processes.
     * - `'full'` for normal runtime, serial tests, and parallel test workers.
     *
     * @param array<int|string, mixed> $argv
     * @param array<string, mixed>|null $env Optional env map override (defaults to process env)
     *
     * @return 'full'|'preprocessor'|'skip'
     */
    public static function resolveBootMode(array $argv, ?array $env = null): string
    {
        $binary = '';
        $hasParallelArg = false;

        if (isset($argv[0]) && \is_string($argv[0])) {
            $candidate = $argv[0];
            $baseArg0 = strtolower(basename(str_replace('\\', '/', $candidate)));
            if (\in_array($baseArg0, ['php', 'php.exe', 'php-cgi', 'php-fpm'], true) && isset($argv[1]) && \is_string($argv[1])) {
                $candidate = $argv[1];
            }

            $rawBinary = strtolower(basename(str_replace('\\', '/', $candidate)));
            foreach (['.phar', '.bat', '.exe', '.cmd'] as $ext) {
                if (str_ends_with($rawBinary, $ext)) {
                    $rawBinary = substr($rawBinary, 0, -\strlen($ext));

                    break;
                }
            }
            $binary = $rawBinary;
        }

        $toolingBinaries = [
            'phpstan' => true,
            'psalm' => true,
            'php-cs-fixer' => true,
            'phpcs' => true,
            'phpcbf' => true,
            'pint' => true,
            'rector' => true,
            'mago' => true,
            'composer' => true,
            'deptrac' => true,
            'phan' => true,
        ];

        if (isset($toolingBinaries[$binary])) {
            return 'skip';
        }

        foreach ($argv as $arg) {
            if (! \is_string($arg)) {
                continue;
            }
            if (
                str_starts_with($arg, '--parallel')
                || $arg === '-p'
                || (str_starts_with($arg, '-p') && \strlen($arg) > 2 && ctype_digit(substr($arg, 2)))
                || str_starts_with($arg, '--processes')
            ) {
                $hasParallelArg = true;

                break;
            }
        }

        $isParallelRunner = ($binary === 'paratest') || ($binary === 'pest' && $hasParallelArg);
        if ($isParallelRunner && ! self::isParallelWorkerEnv($env)) {
            return 'preprocessor';
        }

        return 'full';
    }

    private static function registerRuntimeHooks(): void
    {
        TypePHP::registerInternalPath(__DIR__);
        TphpAutoloader::register();
        TypePHP::registerPreprocessor('tphp', Transpiler::transpile(...), Transpiler::CACHE_VERSION);

        if (! self::$locatorRegistered) {
            TypePHP::registerClassLocator(TphpAutoloader::findFile(...));
            self::$locatorRegistered = true;
        }
    }

    /**
     * @param array<string, mixed>|null $env
     */
    private static function isParallelWorkerEnv(?array $env = null): bool
    {
        $workerVars = ['TEST_TOKEN', 'PARATEST', 'PEST_PARALLEL_WORKER_ID'];

        foreach ($workerVars as $key) {
            if ($env !== null) {
                $val = $env[$key] ?? null;
                if (\is_scalar($val) && (string) $val !== '') {
                    return true;
                }

                continue;
            }

            $fromGetEnv = getenv($key);
            if ($fromGetEnv !== false && $fromGetEnv !== '') {
                return true;
            }

            foreach ([$_ENV[$key] ?? null, $_SERVER[$key] ?? null] as $superVal) {
                if (\is_scalar($superVal) && (string) $superVal !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Transpiles `.tphp` source code into valid PHP 8.3+ with squished PHPDocs and 1-to-1 line numbers.
     */
    public static function transpile(string $source, string $filePath = ''): string
    {
        return Transpiler::transpile($source, $filePath);
    }

    /**
     * Transpiles `.tphp` source code and returns the generated PHP, bidirectional `SourceMap`,
     * and (when `$tolerant` is true) any recovered `TranspileError` diagnostics for IDE/LSP use.
     */
    public static function transpileWithMap(
        string $source,
        string $filePath = '',
        bool $tolerant = false,
        bool $lspMode = false,
    ): TranspileResult {
        return Transpiler::transpileWithMap($source, $filePath, $tolerant, $lspMode);
    }

    /**
     * Locates the `.tphp` file defining `$fqcn` via PSR-4 or classmap without loading it.
     */
    public static function findFile(string $fqcn): ?string
    {
        return TphpAutoloader::findFile($fqcn);
    }

    /**
     * Registers an additional PSR-4 prefix -> directory mapping for `.tphp` lookup.
     */
    public static function addPsr4(string $prefix, string $directory): void
    {
        TphpAutoloader::addPsr4($prefix, $directory);
    }

    /**
     * Registers an additional file or directory to scan for `.tphp` classmap entries.
     */
    public static function addClassMapPath(string $path): void
    {
        TphpAutoloader::addClassMapPath($path);
    }

    /**
     * @return array{
     *     paths: list<string>,
     *     exclude: list<string>,
     *     out_dir: ?string,
     *     emit_autoload: bool,
     *     copy_php: bool,
     *     files: list<string>,
     *     rewrite_requires: bool,
     *     check_before_build: bool,
     *     hooks: array{after_build: list<callable(list<string>, ?string): void|AfterBuildHook|class-string<AfterBuildHook>>},
     *     fmt: array{
     *         indent_size: int,
     *         use_tabs: bool,
     *         max_line_length: int|false,
     *         multiline_semicolon: 'same_line'|'new_line'|'preserve',
     *         short_closure_space: bool,
     *         not_operator_space: bool,
     *         blank_line_between_enum_cases: bool,
     *         blank_line_between_constants: bool,
     *         blank_line_between_properties: bool,
     *         multiline_docblocks: bool,
     *         sort_imports: false|'alpha'|'length',
     *         new_without_parentheses: bool|'auto',
     *         primary_constructor_brace: 'auto'|'new_line'|'same_line',
     *         primary_constructor_body: 'preserve'|'semicolon'|'braces',
     *         sort_methods: false|list<'construct'|'destruct'|'magic'|'magic_short'|'magic_long'|'abstract'|'static'|'static_short'|'static_long'|'public_static'|'public_static_short'|'public_static_long'|'protected_static'|'protected_static_short'|'protected_static_long'|'private_static'|'private_static_short'|'private_static_long'|'public'|'public_short'|'public_long'|'protected'|'protected_short'|'protected_long'|'private'|'private_short'|'private_long'|'short'|'long'>,
     *         sort_properties: false|list<'static'|'public_static'|'protected_static'|'private_static'|'public'|'protected'|'private'>,
     *         exclude: list<string>
     *     },
     *     check: array{
     *         tool: string
     *     }
     * }
     */
    public static function getConfig(): array
    {
        return Config::get();
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function setConfig(array $config): void
    {
        Config::set($config);
    }

    public static function reset(): void
    {
        self::$disabledByPreprocessorOnly = false;
        Config::reset();
        FormatOptions::reset();
        FeatureRegistry::reset();
        TphpAutoloader::reset();
        GenericArityChecker::reset();
        HoverEnricher::reset();
        ComposerProjectIndex::reset();
        CompletionEnricher::reset();
        DefinitionEnricher::reset();
    }
}
