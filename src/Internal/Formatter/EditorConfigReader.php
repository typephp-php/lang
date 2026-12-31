<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

use TypePHP\Lang\Internal\Util\PathUtil;

/**
 * Pure-PHP, 100% regex-free `.editorconfig` reader with `filemtime()` caching.
 * Supports `root = true`, hierarchical overrides, standard globs (`*`, `**`, `?`,
 * `[seq]`, `[!seq]`, `{a,b}`, leading `/`), and formatter keys (`indent_style`,
 * `indent_size`, `tab_width`, `max_line_length`).
 *
 * @phpstan-type EditorConfigSection array{
 *     pattern: string,
 *     props: array<string, string>
 * }
 * @phpstan-type EditorConfigFile array{
 *     mtime: int,
 *     size: int,
 *     root: bool,
 *     sections: list<EditorConfigSection>
 * }
 * @phpstan-type ResolvedEditorConfig array{
 *     indent_size?: int,
 *     use_tabs?: bool,
 *     max_line_length?: int|false
 * }
 *
 * @internal
 */
final class EditorConfigReader
{
    private const int MAX_BRACE_EXPANSIONS = 64;

    /**
     * @var array<string, EditorConfigFile>
     */
    private static array $fileCache = [];

    public static function reset(): void
    {
        self::$fileCache = [];
    }

    /**
     * Resolves merged formatter settings from `.editorconfig` files governing `$filePath`.
     *
     * @return ResolvedEditorConfig
     */
    public static function forFile(string $filePath): array
    {
        if ($filePath === '') {
            return [];
        }

        $canonicalFile = PathUtil::canonicalize($filePath);
        $chain = self::collectChain(\dirname($canonicalFile));
        if ($chain === []) {
            return [];
        }

        /** @var array<string, string> $merged */
        $merged = [];

        foreach ($chain as $entry) {
            $dirPrefix = str_ends_with($entry['dir'], '/') ? $entry['dir'] : ($entry['dir'] . '/');
            $isWin = \DIRECTORY_SEPARATOR === '\\' || (\strlen($canonicalFile) >= 2 && $canonicalFile[1] === ':');
            $matchesDir = $isWin
                ? str_starts_with(strtolower($canonicalFile), strtolower($dirPrefix))
                : str_starts_with($canonicalFile, $dirPrefix);
            if (! $matchesDir) {
                continue;
            }
            $relPath = substr($canonicalFile, \strlen($dirPrefix));

            foreach ($entry['data']['sections'] as $section) {
                if (self::matchesSection($section['pattern'], $relPath)) {
                    foreach ($section['props'] as $key => $val) {
                        $merged[$key] = $val;
                    }
                }
            }
        }

        if ($merged === []) {
            return [];
        }

        /** @var ResolvedEditorConfig $result */
        $result = [];

        $indentStyle = $merged['indent_style'] ?? null;
        if ($indentStyle === 'tab') {
            $result['use_tabs'] = true;
        } elseif ($indentStyle === 'space') {
            $result['use_tabs'] = false;
        }

        $tabWidth = null;
        $rawTabWidth = $merged['tab_width'] ?? null;
        if ($rawTabWidth !== null && ctype_digit($rawTabWidth) && (int) $rawTabWidth >= 1) {
            $tabWidth = min(16, (int) $rawTabWidth);
        }

        $rawIndentSize = $merged['indent_size'] ?? null;
        if ($rawIndentSize !== null) {
            if ($rawIndentSize === 'tab') {
                if ($tabWidth !== null) {
                    $result['indent_size'] = $tabWidth;
                }
            } elseif (ctype_digit($rawIndentSize) && (int) $rawIndentSize >= 1) {
                $result['indent_size'] = min(16, (int) $rawIndentSize);
            }
        } elseif ($indentStyle === 'tab' && $tabWidth !== null) {
            $result['indent_size'] = $tabWidth;
        }

        $rawMaxLine = $merged['max_line_length'] ?? null;
        if ($rawMaxLine !== null) {
            if ($rawMaxLine === 'off') {
                $result['max_line_length'] = false;
            } elseif (ctype_digit($rawMaxLine) && (int) $rawMaxLine >= 1) {
                $result['max_line_length'] = (int) $rawMaxLine;
            }
        }

        return $result;
    }

    /**
     * Produces a deterministic cache fingerprint across all `.editorconfig` files governing `$files`
     * so `FmtManifest` invalidates automatically when any `.editorconfig` changes.
     *
     * @param list<string> $files
     */
    public static function fingerprintForFiles(array $files): string
    {
        /** @var array<string, string> $seen */
        $seen = [];
        /** @var array<string, true> $visitedDirs */
        $visitedDirs = [];

        foreach ($files as $file) {
            $dir = \dirname(PathUtil::canonicalize($file));
            if (isset($visitedDirs[$dir])) {
                continue;
            }
            $visitedDirs[$dir] = true;

            foreach (self::collectChain($dir) as $entry) {
                $path = $entry['path'];
                if (! isset($seen[$path])) {
                    $seen[$path] = $path . ':' . $entry['data']['mtime'] . ':' . $entry['data']['size'];
                }
            }
        }

        if ($seen === []) {
            return '';
        }

        ksort($seen);

        return sha1(implode("\n", $seen));
    }

    /**
     * Walks upward from `$startDir` until `root = true` or filesystem root, returning entries
     * ordered from rootmost to closest.
     *
     * @return list<array{dir: string, path: string, data: EditorConfigFile}>
     */
    private static function collectChain(string $startDir): array
    {
        /** @var list<array{dir: string, path: string, data: EditorConfigFile}> $chain */
        $chain = [];
        $dir = self::normalizeDir($startDir);
        /** @var array<string, true> $visited */
        $visited = [];

        while ($dir !== '' && $dir !== '.' && ! isset($visited[$dir])) {
            $visited[$dir] = true;
            $base = rtrim($dir, '/');
            $candidate = ($base === '' ? '' : $base) . '/.editorconfig';

            if (is_file($candidate)) {
                $parsed = self::loadFile($candidate);
                $chain[] = [
                    'dir' => $dir,
                    'path' => $candidate,
                    'data' => $parsed,
                ];
                if ($parsed['root']) {
                    break;
                }
            }

            $parent = self::normalizeDir(\dirname($dir));
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }

        return array_reverse($chain);
    }

    private static function normalizeDir(string $path): string
    {
        $norm = str_replace('\\', '/', $path);
        if ($norm === '/') {
            return '/';
        }

        if (\strlen($norm) === 3 && ctype_alpha($norm[0]) && $norm[1] === ':' && $norm[2] === '/') {
            return $norm;
        }

        return rtrim($norm, '/');
    }

    /**
     * @return EditorConfigFile
     */
    private static function loadFile(string $path): array
    {
        clearstatcache(true, $path);
        $rawMtime = @filemtime($path);
        $rawSize = @filesize($path);
        $mtime = $rawMtime !== false ? $rawMtime : 0;
        $size = $rawSize !== false ? $rawSize : 0;

        if (
            isset(self::$fileCache[$path])
            && self::$fileCache[$path]['mtime'] === $mtime
            && self::$fileCache[$path]['size'] === $size
        ) {
            return self::$fileCache[$path];
        }

        $raw = @file_get_contents($path);
        $parsed = self::parseContent(\is_string($raw) ? $raw : '', $mtime, $size);
        self::$fileCache[$path] = $parsed;

        return $parsed;
    }

    /**
     * @return EditorConfigFile
     */
    private static function parseContent(string $content, int $mtime, int $size): array
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        $lines = explode("\n", str_replace("\r\n", "\n", $content));
        $isRoot = false;
        /** @var list<EditorConfigSection> $sections */
        $sections = [];
        $currentPattern = null;
        /** @var array<string, string> $currentProps */
        $currentProps = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed[0] === '#' || $trimmed[0] === ';') {
                continue;
            }

            if ($trimmed[0] === '[' && str_ends_with($trimmed, ']')) {
                if ($currentPattern !== null && $currentProps !== []) {
                    $sections[] = ['pattern' => $currentPattern, 'props' => $currentProps];
                }
                $currentPattern = substr($trimmed, 1, -1);
                $currentProps = [];

                continue;
            }

            $eqPos = strpos($trimmed, '=');
            if ($eqPos === false) {
                $eqPos = strpos($trimmed, ':');
            }
            if ($eqPos === false) {
                continue;
            }

            $key = strtolower(trim(substr($trimmed, 0, $eqPos)));
            $val = strtolower(trim(substr($trimmed, $eqPos + 1)));
            if ($key === '') {
                continue;
            }

            if ($currentPattern === null) {
                if ($key === 'root' && $val === 'true') {
                    $isRoot = true;
                }

                continue;
            }

            $currentProps[$key] = $val;
        }

        if ($currentPattern !== null && $currentProps !== []) {
            $sections[] = ['pattern' => $currentPattern, 'props' => $currentProps];
        }

        return [
            'mtime' => $mtime,
            'size' => $size,
            'root' => $isRoot,
            'sections' => $sections,
        ];
    }

    private static function matchesSection(string $pattern, string $relPath): bool
    {
        $hasSlash = str_contains($pattern, '/');
        $target = $hasSlash ? $relPath : basename($relPath);
        $cleanPattern = $hasSlash ? ltrim($pattern, '/') : $pattern;

        foreach (self::expandBraces($cleanPattern) as $expanded) {
            if (self::matchSimpleGlob($expanded, $target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function expandBraces(string $pattern): array
    {
        $openIdx = self::findTopLevelOpenBrace($pattern);
        if ($openIdx === null) {
            return [$pattern];
        }

        $closeIdx = self::findMatchingCloseBrace($pattern, $openIdx);
        if ($closeIdx === null) {
            return [$pattern];
        }

        $prefix = substr($pattern, 0, $openIdx);
        $suffix = substr($pattern, $closeIdx + 1);
        $inner = substr($pattern, $openIdx + 1, $closeIdx - $openIdx - 1);
        $parts = self::splitTopLevelCommas($inner);

        if (\count($parts) <= 1) {
            return [$pattern];
        }

        /** @var list<string> $results */
        $results = [];
        foreach ($parts as $part) {
            foreach (self::expandBraces($prefix . $part . $suffix) as $expanded) {
                $results[] = $expanded;
                if (\count($results) >= self::MAX_BRACE_EXPANSIONS) {
                    return $results;
                }
            }
        }

        return $results;
    }

    private static function findTopLevelOpenBrace(string $pattern): ?int
    {
        $len = \strlen($pattern);
        $inBracket = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $pattern[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $i++;

                continue;
            }
            if ($ch === '[') {
                $inBracket = true;
            } elseif ($ch === ']') {
                $inBracket = false;
            } elseif (! $inBracket && $ch === '{') {
                return $i;
            }
        }

        return null;
    }

    private static function findMatchingCloseBrace(string $pattern, int $openIdx): ?int
    {
        $len = \strlen($pattern);
        $depth = 0;
        $inBracket = false;

        for ($i = $openIdx; $i < $len; $i++) {
            $ch = $pattern[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $i++;

                continue;
            }
            if ($ch === '[') {
                $inBracket = true;
            } elseif ($ch === ']') {
                $inBracket = false;
            } elseif (! $inBracket) {
                if ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}') {
                    $depth--;
                    if ($depth === 0) {
                        return $i;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function splitTopLevelCommas(string $inner): array
    {
        $len = \strlen($inner);
        $depth = 0;
        $inBracket = false;
        $start = 0;
        /** @var list<string> $parts */
        $parts = [];

        for ($i = 0; $i < $len; $i++) {
            $ch = $inner[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $i++;

                continue;
            }
            if ($ch === '[') {
                $inBracket = true;
            } elseif ($ch === ']') {
                $inBracket = false;
            } elseif (! $inBracket) {
                if ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}' && $depth > 0) {
                    $depth--;
                } elseif ($ch === ',' && $depth === 0) {
                    $parts[] = substr($inner, $start, $i - $start);
                    $start = $i + 1;
                }
            }
        }

        $parts[] = substr($inner, $start);

        return $parts;
    }

    /**
     * @param array<string, bool> $memo
     */
    private static function matchSimpleGlob(string $pattern, string $text, int $pi = 0, int $ti = 0, array &$memo = []): bool
    {
        $key = $pi . ':' . $ti;
        if (isset($memo[$key])) {
            return $memo[$key];
        }

        $pLen = \strlen($pattern);
        $tLen = \strlen($text);

        if ($pi === $pLen) {
            return $memo[$key] = ($ti === $tLen);
        }

        $pCh = $pattern[$pi];

        if ($pCh === '\\' && $pi + 1 < $pLen) {
            $ok = $ti < $tLen && $text[$ti] === $pattern[$pi + 1]
                && self::matchSimpleGlob($pattern, $text, $pi + 2, $ti + 1, $memo);

            return $memo[$key] = $ok;
        }

        if ($pCh === '*') {
            if ($pi + 1 < $pLen && $pattern[$pi + 1] === '*') {
                $nextPi = $pi + 2;
                if ($nextPi < $pLen && $pattern[$nextPi] === '/') {
                    if (self::matchSimpleGlob($pattern, $text, $nextPi + 1, $ti, $memo)) {
                        return $memo[$key] = true;
                    }
                    $ok = $ti < $tLen && self::matchSimpleGlob($pattern, $text, $pi, $ti + 1, $memo);

                    return $memo[$key] = $ok;
                }

                if (self::matchSimpleGlob($pattern, $text, $nextPi, $ti, $memo)) {
                    return $memo[$key] = true;
                }
                $ok = $ti < $tLen && self::matchSimpleGlob($pattern, $text, $pi, $ti + 1, $memo);

                return $memo[$key] = $ok;
            }

            if (self::matchSimpleGlob($pattern, $text, $pi + 1, $ti, $memo)) {
                return $memo[$key] = true;
            }
            $ok = $ti < $tLen && $text[$ti] !== '/' && self::matchSimpleGlob($pattern, $text, $pi, $ti + 1, $memo);

            return $memo[$key] = $ok;
        }

        if ($ti === $tLen) {
            return $memo[$key] = false;
        }

        if ($pCh === '?') {
            $ok = $text[$ti] !== '/' && self::matchSimpleGlob($pattern, $text, $pi + 1, $ti + 1, $memo);

            return $memo[$key] = $ok;
        }

        if ($pCh === '[') {
            $closeIdx = strpos($pattern, ']', $pi + 1);
            if ($closeIdx !== false) {
                $class = substr($pattern, $pi + 1, $closeIdx - $pi - 1);
                $negate = $class !== '' && ($class[0] === '!' || $class[0] === '^');
                if ($negate) {
                    $class = substr($class, 1);
                }
                $matched = self::matchCharClass($class, $text[$ti]);
                if ($text[$ti] !== '/' && ($negate ? ! $matched : $matched)) {
                    return $memo[$key] = self::matchSimpleGlob($pattern, $text, $closeIdx + 1, $ti + 1, $memo);
                }

                return $memo[$key] = false;
            }
        }

        $ok = $text[$ti] === $pCh && self::matchSimpleGlob($pattern, $text, $pi + 1, $ti + 1, $memo);

        return $memo[$key] = $ok;
    }

    private static function matchCharClass(string $class, string $ch): bool
    {
        $len = \strlen($class);
        for ($i = 0; $i < $len; $i++) {
            if ($i + 2 < $len && $class[$i + 1] === '-') {
                if ($ch >= $class[$i] && $ch <= $class[$i + 2]) {
                    return true;
                }
                $i += 2;

                continue;
            }
            if ($class[$i] === $ch) {
                return true;
            }
        }

        return false;
    }
}
