<?php

declare(strict_types=1);

namespace TypePHP\Lang;

use TypePHP\Lang\Build\AfterBuildHook;
use TypePHP\Lang\Internal\Autoload\TphpAutoloader;
use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Internal\Lsp\GenericArityChecker;
use TypePHP\Lang\Internal\Transpiler\Transpiler;
use TypePHP\TypePHP;

/**
 * Public facade for `typephp/lang` (`.tphp`).
 */
final class Lang
{
    private static bool $locatorRegistered = false;

    /**
     * Registers `.tphp` autoloading, preprocessor, class locator, and internal path exclusion,
     * then boots TypePHP's stream wrapper (idempotent).
     */
    public static function boot(): void
    {
        TphpAutoloader::register();

        TypePHP::registerInternalPath(__DIR__);
        TypePHP::registerPreprocessor('tphp', Transpiler::transpile(...));

        if (! self::$locatorRegistered) {
            TypePHP::registerClassLocator(TphpAutoloader::findFile(...));
            self::$locatorRegistered = true;
        }

        TypePHP::boot();
    }

    /**
     * Transpiles `.tphp` source code into valid PHP 8.2+ with squished PHPDocs and 1-to-1 line numbers.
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
     *     hooks: array{after_build: list<callable(list<string>, ?string): void|AfterBuildHook|class-string<AfterBuildHook>>}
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
        Config::reset();
        TphpAutoloader::reset();
        GenericArityChecker::reset();
    }
}
