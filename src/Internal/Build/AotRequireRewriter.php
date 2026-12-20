<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Build;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Pure `\PhpToken` AOT rewriter converting static literal `require`/`include` targets
 * ending in `.tphp` into `.php` when the target is part of the compiled build, while
 * reporting uncompiled `.tphp` targets, split unrewritable `.tphp` literals, `_external/`
 * path mismatches, and handwritten `.php` siblings missing in isolated `out_dir` builds
 * without `copy_php`.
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
final class AotRequireRewriter
{
    private const INCLUDE_TOKENS = [
        \T_REQUIRE => 'require',
        \T_REQUIRE_ONCE => 'require_once',
        \T_INCLUDE => 'include',
        \T_INCLUDE_ONCE => 'include_once',
    ];

    private const DISALLOWED_PREV_TOKENS = [
        \T_OBJECT_OPERATOR => true,
        \T_NULLSAFE_OBJECT_OPERATOR => true,
        \T_DOUBLE_COLON => true,
        \T_FUNCTION => true,
        \T_CONST => true,
    ];

    private const VALID_EXPR_TERMINATORS = [
        \T_CLOSE_TAG => true,
        \T_LOGICAL_OR => true,
        \T_LOGICAL_AND => true,
        \T_BOOLEAN_OR => true,
        \T_BOOLEAN_AND => true,
        \T_COALESCE => true,
        \T_DOUBLE_ARROW => true,
    ];

    /**
     * Rewrites static literal `.tphp` paths inside `require`/`require_once`/`include`/`include_once`
     * expressions in `$php` and collects any production-readiness diagnostics.
     *
     * @param array<string, string> $compiledSourceMap Canonical `.tphp` source path => canonical output `.php` path
     *
     * @return array{code: string, diagnostics: list<BuildDiagnostic>}
     */
    public static function rewrite(
        string $php,
        string $sourceFile,
        string $targetPhp,
        array $compiledSourceMap,
        string $projectRoot,
        ?string $resolvedOutDir,
        bool $copyPhp,
    ): array {
        if ($php === '' || (stripos($php, 'require') === false && stripos($php, 'include') === false)) {
            return ['code' => $php, 'diagnostics' => []];
        }

        $stream = TokenStream::fromSource($php, $sourceFile);
        $patches = new PatchSet();
        /** @var list<BuildDiagnostic> $diagnostics */
        $diagnostics = [];

        $sourceDir = \dirname(self::normalizePath($sourceFile));
        $targetDir = \dirname(self::normalizePath($targetPhp));
        $normRoot = self::canonicalizePath($projectRoot);
        $normOutDir = $resolvedOutDir !== null ? self::canonicalizePath($resolvedOutDir) : null;

        /** @var array<string, true> $compiledOutputTargets */
        $compiledOutputTargets = [];
        foreach ($compiledSourceMap as $outPath) {
            $compiledOutputTargets[self::canonicalizePath($outPath)] = true;
        }

        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            $keyword = self::INCLUDE_TOKENS[$tok->id] ?? null;
            if ($keyword === null) {
                $stream->advance();

                continue;
            }

            $prev = self::previousSignificantToken($stream, $stream->index());
            if ($prev !== null && isset(self::DISALLOWED_PREV_TOKENS[$prev->id])) {
                $stream->advance();

                continue;
            }

            $line = $tok->line;
            $stream->advance();
            $stream->skipTrivia();

            $expr = self::parseStaticPathExpression($stream);
            if ($expr === null) {
                continue;
            }

            $tail = $expr['tail'];
            $lowerTail = strtolower($tail);
            $isTphp = str_ends_with($lowerTail, '.tphp');
            $isPhp = str_ends_with($lowerTail, '.php');

            if (! $isTphp && ! $isPhp) {
                continue;
            }

            $levels = $expr['levels'];
            $isDirAnchored = $levels !== null;

            if ($isDirAnchored) {
                $sourceBase = $levels === 0 ? $sourceDir : \dirname($sourceDir, $levels);
                $targetBase = $levels === 0 ? $targetDir : \dirname($targetDir, $levels);
                $sourceEval = self::normalizePath($sourceBase . $tail);
                $targetEvalBase = $targetBase;
            } elseif (self::isAbsolutePath($tail)) {
                $sourceEval = self::normalizePath($tail);
                $targetEvalBase = null;
            } else {
                $sourceEval = self::normalizePath($sourceDir . '/' . $tail);
                $targetEvalBase = $targetDir;
            }

            $canonicalSource = self::canonicalizePath($sourceEval);

            if ($isTphp && ! isset($compiledSourceMap[$canonicalSource]) && ! $isDirAnchored && ! self::isAbsolutePath($tail)) {
                $rootCandidate = self::canonicalizePath(self::normalizePath($normRoot . '/' . $tail));
                if (isset($compiledSourceMap[$rootCandidate])) {
                    $canonicalSource = $rootCandidate;
                    $targetEvalBase = $normRoot;
                }
            }

            if ($isTphp) {
                if (! isset($compiledSourceMap[$canonicalSource])) {
                    $diagnostics[] = [
                        'severity' => 'error',
                        'code' => 'uncompiled_tphp_require',
                        'file' => $sourceFile,
                        'line' => $line,
                        'message' => "Static {$keyword} references '{$tail}', which is not included in the build (add it to lang.paths or switch to a .php entrypoint).",
                    ];

                    continue;
                }

                $expectedOutput = self::canonicalizePath($compiledSourceMap[$canonicalSource]);
                $rewrittenTail = substr($tail, 0, -5) . '.php';
                $rewrittenEval = $targetEvalBase !== null
                    ? ($isDirAnchored
                        ? self::normalizePath($targetEvalBase . $rewrittenTail)
                        : self::normalizePath($targetEvalBase . '/' . $rewrittenTail))
                    : self::normalizePath(substr($sourceEval, 0, -5) . '.php');
                $canonicalRewritten = self::canonicalizePath($rewrittenEval);

                if ($normOutDir !== null && $canonicalRewritten !== $expectedOutput) {
                    $diagnostics[] = [
                        'severity' => 'warning',
                        'code' => 'external_out_dir_require',
                        'file' => $sourceFile,
                        'line' => $line,
                        'message' => "Static {$keyword} references '{$tail}', whose compiled output '{$expectedOutput}' does not match '{$canonicalRewritten}' under out_dir.",
                    ];

                    continue;
                }

                $lastToken = $expr['lastToken'];
                $tokLen = \strlen($lastToken->text);
                $extStart = $lastToken->pos + $tokLen - 6;
                $extEnd = $lastToken->pos + $tokLen - 1;

                if ($extStart > $lastToken->pos && strtolower(substr($php, $extStart, 5)) === '.tphp') {
                    $patches->add($extStart, $extEnd, '.php');
                } else {
                    $diagnostics[] = [
                        'severity' => 'error',
                        'code' => 'unrewritable_tphp_require',
                        'file' => $sourceFile,
                        'line' => $line,
                        'message' => "Static {$keyword} splits the '.tphp' extension across tokens ('{$tail}') and could not be rewritten safely to '.php'. Combine the filename into a single string literal.",
                    ];
                }

                continue;
            }

            if ($normOutDir !== null && ! $copyPhp && $isDirAnchored && $targetEvalBase !== null) {
                $outputEval = self::canonicalizePath(self::normalizePath($targetEvalBase . $tail));

                if (isset($compiledOutputTargets[$outputEval])) {
                    continue;
                }

                if (
                    is_file($canonicalSource)
                    && str_starts_with($canonicalSource, $normRoot . '/')
                    && ! str_starts_with($canonicalSource, $normOutDir . '/')
                ) {
                    $diagnostics[] = [
                        'severity' => 'warning',
                        'code' => 'missing_php_sibling',
                        'file' => $sourceFile,
                        'line' => $line,
                        'message' => "Static {$keyword} references '{$tail}' relative to __DIR__, which will not exist under out_dir unless 'copy_php' => true is enabled (or use 'out_dir' => null).",
                    ];
                }
            }
        }

        return [
            'code' => $patches->apply($php),
            'diagnostics' => $diagnostics,
        ];
    }

    /**
     * Parses a static `require`/`include` path expression composed of an optional leading
     * `__DIR__` / `dirname(__DIR__[, N])` / `dirname(__FILE__[, N])` base concatenated with
     * constant string literals and `DIRECTORY_SEPARATOR`. Returns `null` for dynamic variables,
     * expressions, or interpolated strings.
     *
     * @return array{levels: int<0, max>|null, tail: string, lastToken: PhpToken}|null
     */
    private static function parseStaticPathExpression(TokenStream $stream): ?array
    {
        $parenBalance = 0;

        while ($stream->currentText() === '(') {
            $parenBalance++;
            $stream->advance();
            $stream->skipTrivia();
        }

        $levels = self::tryConsumeDirLevels($stream);
        $tail = '';
        /** @var PhpToken|null $lastToken */
        $lastToken = null;

        if ($levels === null) {
            $first = $stream->current();
            if ($first === null) {
                return null;
            }

            if (self::isDirectorySeparatorToken($first)) {
                $tail = '/';
                $stream->advance();
            } elseif ($first->id === \T_CONSTANT_ENCAPSED_STRING) {
                $decoded = self::decodeConstantString($first->text);
                if ($decoded === null) {
                    return null;
                }
                $tail = $decoded;
                $lastToken = $first;
                $stream->advance();
            } else {
                return null;
            }
        }

        while (true) {
            $stream->skipTrivia();

            while ($parenBalance > 0 && $stream->currentText() === ')') {
                $parenBalance--;
                $stream->advance();
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== '.') {
                break;
            }

            $stream->advance();
            $stream->skipTrivia();

            $segTok = $stream->current();
            if ($segTok === null) {
                return null;
            }

            if (self::isDirectorySeparatorToken($segTok)) {
                $tail .= '/';
                $stream->advance();

                continue;
            }

            if ($segTok->id !== \T_CONSTANT_ENCAPSED_STRING) {
                return null;
            }

            $decoded = self::decodeConstantString($segTok->text);
            if ($decoded === null) {
                return null;
            }

            $tail .= $decoded;
            $lastToken = $segTok;
            $stream->advance();
        }

        if ($parenBalance !== 0 || $lastToken === null) {
            return null;
        }

        $term = $stream->current();
        if (
            $term !== null
            && $term->text !== ';'
            && $term->text !== ','
            && $term->text !== ']'
            && $term->text !== ')'
            && ! isset(self::VALID_EXPR_TERMINATORS[$term->id])
        ) {
            return null;
        }

        return [
            'levels' => $levels,
            'tail' => $tail,
            'lastToken' => $lastToken,
        ];
    }

    /**
     * Parses `__DIR__` (`0`) or nested `dirname(__DIR__[, N])` / `dirname(__FILE__[, N])` (`>= 0`) expressions.
     *
     * @return int<0, max>|null
     */
    private static function tryConsumeDirLevels(TokenStream $stream): ?int
    {
        $tok = $stream->current();
        if ($tok === null) {
            return null;
        }

        if ($tok->id === \T_DIR) {
            $stream->advance();

            return 0;
        }

        $lower = strtolower($tok->text);
        $isDirname = ($tok->id === \T_STRING && $lower === 'dirname')
            || ($tok->id === \T_NAME_FULLY_QUALIFIED && $lower === '\dirname');

        if (! $isDirname) {
            return null;
        }

        $cp = $stream->checkpoint();
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() !== '(') {
            $stream->rollback($cp);

            return null;
        }

        $stream->advance();
        $stream->skipTrivia();

        $innerLevels = null;
        if ($stream->currentId() === \T_FILE) {
            $stream->advance();
        } else {
            $innerLevels = self::tryConsumeDirLevels($stream);
            if ($innerLevels === null) {
                $stream->rollback($cp);

                return null;
            }
        }

        $stream->skipTrivia();
        $extraLevels = 1;

        if ($stream->currentText() === ',') {
            $stream->advance();
            $stream->skipTrivia();
            $numTok = $stream->current();
            if ($numTok === null || $numTok->id !== \T_LNUMBER || ! ctype_digit($numTok->text)) {
                $stream->rollback($cp);

                return null;
            }
            $parsed = (int) $numTok->text;
            if ($parsed < 1) {
                $stream->rollback($cp);

                return null;
            }
            $extraLevels = $parsed;
            $stream->advance();
            $stream->skipTrivia();
        }

        if ($stream->currentText() !== ')') {
            $stream->rollback($cp);

            return null;
        }

        $stream->advance();

        if ($innerLevels === null) {
            return $extraLevels - 1;
        }

        return $innerLevels + $extraLevels;
    }

    private static function isDirectorySeparatorToken(PhpToken $tok): bool
    {
        $upper = strtoupper($tok->text);

        return ($tok->id === \T_STRING && $upper === 'DIRECTORY_SEPARATOR')
            || ($tok->id === \T_NAME_FULLY_QUALIFIED && $upper === '\DIRECTORY_SEPARATOR');
    }

    private static function decodeConstantString(string $raw): ?string
    {
        $len = \strlen($raw);
        if ($len < 2) {
            return null;
        }

        $quote = $raw[0];
        if (($quote !== '\'' && $quote !== '"') || $raw[$len - 1] !== $quote) {
            return null;
        }

        $inner = substr($raw, 1, -1);
        $innerLen = \strlen($inner);
        $out = '';

        for ($i = 0; $i < $innerLen; $i++) {
            $ch = $inner[$i];
            if ($ch === '\\') {
                if ($i + 1 >= $innerLen) {
                    return null;
                }
                $next = $inner[$i + 1];
                if ($quote === '\'') {
                    if ($next === '\\' || $next === '\'') {
                        $out .= $next;
                        $i++;

                        continue;
                    }
                    $out .= $ch;

                    continue;
                }

                if ($next === '\\' || $next === '"' || $next === '$') {
                    $out .= $next;
                    $i++;

                    continue;
                }

                return null;
            }

            $out .= $ch;
        }

        return $out;
    }

    private static function previousSignificantToken(TokenStream $stream, int $beforeIndex): ?PhpToken
    {
        for ($i = $beforeIndex - 1; $i >= 0; $i--) {
            $tok = $stream->tokenAt($i);
            if ($tok !== null && ! TokenStream::isTrivia($tok)) {
                return $tok;
            }
        }

        return null;
    }

    private static function normalizePath(string $path): string
    {
        $norm = str_replace('\\', '/', $path);
        $prefix = '';

        if (\strlen($norm) >= 2 && ctype_alpha($norm[0]) && $norm[1] === ':') {
            $prefix = substr($norm, 0, 2);
            $norm = substr($norm, 2);
        }

        $isAbsolute = str_starts_with($norm, '/');
        /** @var list<string> $parts */
        $parts = [];

        foreach (explode('/', $norm) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if ($parts !== [] && $parts[\count($parts) - 1] !== '..') {
                    array_pop($parts);
                } elseif (! $isAbsolute) {
                    $parts[] = '..';
                }

                continue;
            }
            $parts[] = $seg;
        }

        $joined = implode('/', $parts);
        if ($isAbsolute) {
            return $prefix . '/' . $joined;
        }

        return $prefix . ($joined !== '' ? $joined : '.');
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
