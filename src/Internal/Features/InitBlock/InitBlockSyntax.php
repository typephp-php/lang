<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\InitBlock;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;

/**
 * Single source of truth for recognizing `init { ... }` blocks across Transpiler, Formatter,
 * Sorters, and LSP analyzers.
 *
 * @internal
 */
final class InitBlockSyntax
{
    /**
     * Returns `true` when `$stream` is positioned on the `init` keyword of an `init { ... }` block.
     */
    public static function matches(TokenStream $stream, ?PhpToken $tok = null): bool
    {
        $tok ??= $stream->current();

        return $tok !== null
            && $tok->id === \T_STRING
            && strtolower($tok->text) === 'init'
            && $stream->peekSignificant(1)?->id === \ord('{');
    }

    /**
     * Returns `true` when `$tok` is `init` followed by `{` or `(` (used to reject modifiers on `init`).
     */
    public static function matchesBlockOrParens(TokenStream $stream, ?PhpToken $tok = null): bool
    {
        $tok ??= $stream->current();
        if ($tok === null || $tok->id !== \T_STRING || strtolower($tok->text) !== 'init') {
            return false;
        }
        $next = $stream->peekSignificant(1);

        return $next !== null && ($next->id === \ord('{') || $next->text === '(');
    }

    /**
     * Zero-re-tokenize check for `Formatter`'s pre-collected token stream.
     *
     * @param array{tok: PhpToken, rawIdx: int, text: string, newlinesBefore: int, spaceBefore: bool, isPipe: bool}|null $nextItem
     */
    public static function matchesNextItem(PhpToken $tok, ?array $nextItem): bool
    {
        return $tok->id === \T_STRING
            && strtolower($tok->text) === 'init'
            && $nextItem !== null
            && $nextItem['text'] === '{';
    }

    /**
     * Scans depth-1 declarations of a class body starting at `{` for `init { ... }` blocks.
     *
     * @return list<array{initTok: PhpToken, braceCheckpoint: array{0: int, 1: int}}>
     */
    public static function findDirectInitBlocks(TokenStream $stream): array
    {
        if ($stream->current() === null || ! TokenStream::isOpenBrace($stream->current())) {
            return [];
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $depth = 1;
            $atStmtStart = true;
            /** @var list<array{initTok: PhpToken, braceCheckpoint: array{0: int, 1: int}}> $found */
            $found = [];

            while (! $stream->eof() && $depth > 0) {
                $stream->skipTrivia();
                $tok = $stream->current();
                if ($tok === null) {
                    break;
                }

                if ($tok->id === \T_ATTRIBUTE) {
                    $stream->skipAttributeGroups();

                    continue;
                }

                if (TokenStream::isOpenBrace($tok)) {
                    $depth++;
                    $stream->advance();
                    $atStmtStart = true;

                    continue;
                }

                if (TokenStream::isCloseBrace($tok)) {
                    $depth--;
                    $stream->advance();
                    $atStmtStart = true;

                    continue;
                }

                if ($tok->text === ';') {
                    $stream->advance();
                    $atStmtStart = true;

                    continue;
                }

                if ($depth === 1 && $atStmtStart && $tok->id === \T_STRING && strtolower($tok->text) === 'init') {
                    $afterInitCp = $stream->checkpoint();
                    $stream->advance();
                    $stream->skipTrivia();
                    $braceTok = $stream->current();
                    if ($braceTok !== null && $braceTok->id === \ord('{')) {
                        $found[] = [
                            'initTok' => $tok,
                            'braceCheckpoint' => $stream->checkpoint(),
                        ];
                        $stream->skipBalanced('{', '}');
                        $atStmtStart = true;

                        continue;
                    }
                    $stream->rollback($afterInitCp);
                }

                $stream->advance();
                $atStmtStart = false;
            }

            return $found;
        } finally {
            $stream->rollback($cp);
        }
    }

    /**
     * Scans an `init { ... }` body starting at `{` for direct `parent::__construct(...)` calls,
     * skipping nested classlike bodies where `parent::` binds to the inner class.
     *
     * @return list<array{line: int, startOffset: int, endOffset: int}>
     */
    public static function findManualParentConstructorCalls(TokenStream $stream): array
    {
        if ($stream->current() === null || ! TokenStream::isOpenBrace($stream->current())) {
            return [];
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            $depth = 1;
            /** @var list<array{line: int, startOffset: int, endOffset: int}> $calls */
            $calls = [];

            while (! $stream->eof() && $depth > 0) {
                $stream->skipTrivia();
                $tok = $stream->current();
                if ($tok === null) {
                    break;
                }

                if ($tok->id === \T_ATTRIBUTE) {
                    $stream->skipAttributeGroups();

                    continue;
                }

                if (TphpSyntax::isClassLikeDeclaration($stream, $tok)) {
                    $stream->advance();
                    if (TphpSyntax::advanceToClassBodyOpenBrace($stream)) {
                        $stream->skipBalanced('{', '}');
                    }

                    continue;
                }

                if (TokenStream::isOpenBrace($tok)) {
                    $depth++;
                    $stream->advance();

                    continue;
                }

                if (TokenStream::isCloseBrace($tok)) {
                    $depth--;
                    $stream->advance();

                    continue;
                }

                if (
                    $tok->id === \T_STRING
                    && strtolower($tok->text) === 'parent'
                    && $stream->peekSignificant(1)?->id === \T_DOUBLE_COLON
                ) {
                    $methodTok = $stream->peekSignificant(2);
                    $parenTok = $stream->peekSignificant(3);
                    if (
                        $methodTok !== null
                        && TokenStream::isIdentifierLike($methodTok)
                        && strtolower($methodTok->text) === '__construct'
                        && $parenTok !== null
                        && $parenTok->text === '('
                    ) {
                        $calls[] = [
                            'line' => $tok->line,
                            'startOffset' => $tok->pos,
                            'endOffset' => $methodTok->pos + \strlen($methodTok->text),
                        ];
                    }
                }

                $stream->advance();
            }

            return $calls;
        } finally {
            $stream->rollback($cp);
        }
    }
}
