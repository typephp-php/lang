<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Autoload;

use FilesystemIterator;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * \PhpToken scanner indexing .tphp class/interface/trait/enum declarations to file paths
 * with per-file and per-directory mtime invalidation.
 *
 * @internal
 */
final class ClassMapScanner
{
    private const CLASSLIKE_IDS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
    ];

    private const DISALLOWED_PREV_TOKENS = [
        \T_DOUBLE_COLON => true,
        \T_OBJECT_OPERATOR => true,
        \T_NULLSAFE_OBJECT_OPERATOR => true,
        \T_FUNCTION => true,
        \T_CONST => true,
    ];

    /**
     * @var array<string, array{mtime: int, classes: list<string>}>
     */
    private static array $fileCache = [];

    /**
     * @var array<string, array{dirs: array<string, int>, files: list<string>, map: array<string, string>}>
     */
    private static array $dirCache = [];

    public static function reset(): void
    {
        self::$fileCache = [];
        self::$dirCache = [];
    }

    /**
     * Scans a single `.tphp` file or recursively scans a directory for `.tphp` declarations.
     *
     * @return array<string, string> Lowercased FQCN => normalized absolute file path
     */
    public static function scanPath(string $path): array
    {
        if ($path === '') {
            return [];
        }

        if (is_file($path)) {
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'tphp') {
                return [];
            }

            return self::scanFile($path);
        }

        if (is_dir($path)) {
            return self::scanDirectory($path);
        }

        return [];
    }

    /**
     * @return array<string, string> Lowercased FQCN => normalized file path
     */
    public static function scanDirectory(string $directory): array
    {
        $realDir = realpath($directory);
        $normDir = str_replace('\\', '/', $realDir !== false ? $realDir : $directory);

        if (! is_dir($normDir)) {
            return [];
        }

        if (isset(self::$dirCache[$normDir])) {
            $cached = self::$dirCache[$normDir];
            $allFresh = true;

            foreach ($cached['dirs'] as $cachedDir => $expectedDirMtime) {
                clearstatcache(true, $cachedDir);
                $curDirMtime = @filemtime($cachedDir);
                if ($curDirMtime === false || $curDirMtime !== $expectedDirMtime) {
                    $allFresh = false;

                    break;
                }
            }

            if ($allFresh) {
                foreach ($cached['files'] as $file) {
                    clearstatcache(true, $file);
                    $fMtime = @filemtime($file);
                    if ($fMtime === false || ! isset(self::$fileCache[$file]) || self::$fileCache[$file]['mtime'] !== $fMtime) {
                        $allFresh = false;

                        break;
                    }
                }
            }

            if ($allFresh) {
                return $cached['map'];
            }
        }

        clearstatcache(true, $normDir);
        $rootMtime = @filemtime($normDir);
        /** @var array<string, int> $dirs */
        $dirs = [$normDir => $rootMtime !== false ? $rootMtime : 0];
        /** @var list<string> $files */
        $files = [];
        /** @var array<string, string> $map */
        $map = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($normDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $fileInfo) {
            if (! ($fileInfo instanceof SplFileInfo)) {
                continue;
            }

            if ($fileInfo->isDir()) {
                $realSub = $fileInfo->getRealPath();
                $normSub = str_replace('\\', '/', $realSub !== false ? $realSub : $fileInfo->getPathname());
                clearstatcache(true, $normSub);
                $subMtime = @filemtime($normSub);
                $dirs[$normSub] = $subMtime !== false ? $subMtime : 0;

                continue;
            }

            if (! $fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'tphp') {
                continue;
            }

            $realFile = $fileInfo->getRealPath();
            $filePath = str_replace('\\', '/', $realFile !== false ? $realFile : $fileInfo->getPathname());
            $files[] = $filePath;

            foreach (self::scanFile($filePath) as $lowerFqcn => $resolvedPath) {
                $map[$lowerFqcn] = $resolvedPath;
            }
        }

        self::$dirCache[$normDir] = [
            'dirs' => $dirs,
            'files' => $files,
            'map' => $map,
        ];

        return $map;
    }

    /**
     * @return array<string, string> Lowercased FQCN => normalized file path
     */
    public static function scanFile(string $filePath): array
    {
        $realFile = realpath($filePath);
        $normFile = str_replace('\\', '/', $realFile !== false ? $realFile : $filePath);

        clearstatcache(true, $normFile);
        $mtime = @filemtime($normFile);
        $mtimeInt = $mtime !== false ? $mtime : 0;

        if (isset(self::$fileCache[$normFile]) && self::$fileCache[$normFile]['mtime'] === $mtimeInt) {
            return self::indexList(self::$fileCache[$normFile]['classes'], $normFile);
        }

        $source = @file_get_contents($normFile);
        if ($source === false || $source === '') {
            self::$fileCache[$normFile] = ['mtime' => $mtimeInt, 'classes' => []];

            return [];
        }

        $classes = self::extractDeclaredSymbols($source);
        self::$fileCache[$normFile] = [
            'mtime' => $mtimeInt,
            'classes' => $classes,
        ];

        return self::indexList($classes, $normFile);
    }

    /**
     * Extracts all named class, interface, trait, and enum FQCNs declared in PHP/.tphp source.
     *
     * @return list<string>
     */
    public static function extractDeclaredSymbols(string $source): array
    {
        /** @var list<PhpToken> $tokens */
        $tokens = PhpToken::tokenize($source);
        $count = \count($tokens);
        $namespace = '';
        /** @var list<string> $symbols */
        $symbols = [];

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];

            if ($tok->id === \T_NAMESPACE) {
                $prevSig = self::findPreviousSignificant($tokens, $i);
                if ($prevSig !== null && isset(self::DISALLOWED_PREV_TOKENS[$prevSig->id])) {
                    continue;
                }

                $next = self::findNextSignificantWithIndex($tokens, $i, $count);
                if ($next === null) {
                    continue;
                }

                [$nextIdx, $nextSig] = $next;
                if ($nextSig->text === '{') {
                    $namespace = '';
                    $i = $nextIdx;

                    continue;
                }

                if ($nextSig->id === \T_STRING || $nextSig->id === \T_NAME_QUALIFIED) {
                    $afterName = self::findNextSignificantWithIndex($tokens, $nextIdx, $count);
                    if ($afterName !== null && ($afterName[1]->text === ';' || $afterName[1]->text === '{')) {
                        $namespace = trim($nextSig->text, '\\');
                        $i = $afterName[0];
                    }
                }

                continue;
            }

            if (! isset(self::CLASSLIKE_IDS[$tok->id])) {
                continue;
            }

            // Skip `::class`, `$obj->enum()`, `function enum()`, `const enum`
            $prevSig = self::findPreviousSignificant($tokens, $i);
            if ($prevSig !== null && isset(self::DISALLOWED_PREV_TOKENS[$prevSig->id])) {
                continue;
            }

            // Named declarations always have a `T_STRING` identifier immediately after the keyword
            // (anonymous `new class`, `new class() {}`, `new class extends Foo` do not).
            $next = self::findNextSignificantWithIndex($tokens, $i, $count);
            if ($next === null || $next[1]->id !== \T_STRING) {
                continue;
            }

            $fqcn = $namespace !== '' ? $namespace . '\\' . $next[1]->text : $next[1]->text;
            $symbols[] = $fqcn;
        }

        return $symbols;
    }

    /**
     * @param list<string> $classes
     *
     * @return array<string, string>
     */
    private static function indexList(array $classes, string $normFile): array
    {
        $map = [];
        foreach ($classes as $fqcn) {
            $map[strtolower($fqcn)] = $normFile;
        }

        return $map;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function findPreviousSignificant(array $tokens, int $beforeIndex): ?PhpToken
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            $t = $tokens[$i];
            if ($t->id === \T_WHITESPACE || $t->id === \T_COMMENT || $t->id === \T_DOC_COMMENT) {
                continue;
            }

            return $t;
        }

        return null;
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return array{0: int, 1: PhpToken}|null
     */
    private static function findNextSignificantWithIndex(array $tokens, int $afterIndex, int $count): ?array
    {
        for ($i = $afterIndex + 1; $i < $count; $i++) {
            $t = $tokens[$i];
            if ($t->id === \T_WHITESPACE || $t->id === \T_COMMENT || $t->id === \T_DOC_COMMENT) {
                continue;
            }

            return [$i, $t];
        }

        return null;
    }
}
