<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;

/**
 * Pure `\PhpToken` pre-pass removing redundant PHP 8.4+ parentheses around dereferenced
 * `new` expressions (`(new Foo())->bar()` -> `new Foo()->bar()`, `(new Foo)->bar()` -> `new Foo()->bar()`).
 *
 * @internal
 */
final class NewParenSimplifier
{
    private const array ALLOWED_PREV_TOKEN_IDS = [
        \T_OPEN_TAG => true,
        \T_OPEN_TAG_WITH_ECHO => true,
        \T_RETURN => true,
        \T_ECHO => true,
        \T_PRINT => true,
        \T_THROW => true,
        \T_YIELD => true,
        \T_YIELD_FROM => true,
        \T_CASE => true,
        \T_DOUBLE_ARROW => true,
        \T_COALESCE => true,
        \T_BOOLEAN_AND => true,
        \T_BOOLEAN_OR => true,
        \T_LOGICAL_AND => true,
        \T_LOGICAL_OR => true,
        \T_LOGICAL_XOR => true,
        \T_IS_EQUAL => true,
        \T_IS_IDENTICAL => true,
        \T_IS_NOT_EQUAL => true,
        \T_IS_NOT_IDENTICAL => true,
        \T_SPACESHIP => true,
        \T_IS_SMALLER_OR_EQUAL => true,
        \T_IS_GREATER_OR_EQUAL => true,
        \T_SL => true,
        \T_SR => true,
        \T_POW => true,
        \T_PLUS_EQUAL => true,
        \T_MINUS_EQUAL => true,
        \T_MUL_EQUAL => true,
        \T_DIV_EQUAL => true,
        \T_MOD_EQUAL => true,
        \T_CONCAT_EQUAL => true,
        \T_COALESCE_EQUAL => true,
        \T_AND_EQUAL => true,
        \T_OR_EQUAL => true,
        \T_XOR_EQUAL => true,
        \T_SL_EQUAL => true,
        \T_SR_EQUAL => true,
        \T_POW_EQUAL => true,
    ];

    private const array ALLOWED_PREV_SINGLE_CHARS = [
        ';' => true,
        '{' => true,
        '}' => true,
        '(' => true,
        '[' => true,
        ',' => true,
        ':' => true,
        '?' => true,
        '=' => true,
        '.' => true,
        '+' => true,
        '-' => true,
        '*' => true,
        '/' => true,
        '%' => true,
        '!' => true,
        '@' => true,
        '~' => true,
        '<' => true,
        '>' => true,
        '&' => true,
        '|' => true,
        '^' => true,
    ];

    public static function simplify(string $source): string
    {
        if ($source === '' || stripos($source, 'new') === false || ! str_contains($source, '(')) {
            return $source;
        }

        $stream = TokenStream::fromSource($source);
        $patches = new PatchSet();

        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->text === '(') {
                self::trySimplifyAtOpenParen($stream, $patches);
            }

            $stream->advance();
        }

        return $patches->apply($source);
    }

    private static function trySimplifyAtOpenParen(TokenStream $stream, PatchSet $patches): void
    {
        $openIdx = $stream->index();
        $openTok = $stream->current();
        if ($openTok === null || $openTok->text !== '(') {
            return;
        }

        $prevSig = TphpSyntax::previousSignificantToken($stream, $openIdx);
        if (! self::isAllowedPrecedingToken($prevSig)) {
            return;
        }

        $cp = $stream->checkpoint();

        try {
            $stream->advance();
            if (! self::skipWhitespaceOnly($stream)) {
                return;
            }

            if ($stream->currentId() !== \T_NEW) {
                return;
            }

            $isAnonClass = TphpSyntax::isAnonymousClassAfterNew($stream);
            $stream->advance();
            $stream->skipTrivia();

            $needsCtorParens = false;
            $afterTargetOffset = 0;

            if ($isAnonClass) {
                if (! self::consumeAnonymousClassBody($stream)) {
                    return;
                }
            } else {
                $targetTok = $stream->current();
                if ($targetTok === null) {
                    return;
                }

                if (TokenStream::isNameToken($targetTok) || $targetTok->id === \T_STATIC || $targetTok->id === \T_VARIABLE) {
                    $stream->advance();

                    if ($targetTok->id === \T_VARIABLE) {
                        $afterVar = $stream->peekSignificant();
                        if (
                            $afterVar !== null
                            && (
                                $afterVar->id === \T_OBJECT_OPERATOR
                                || $afterVar->id === \T_NULLSAFE_OBJECT_OPERATOR
                                || $afterVar->id === \T_DOUBLE_COLON
                                || $afterVar->text === '['
                            )
                        ) {
                            return;
                        }
                    }

                    if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
                        TphpSyntax::skipAngles($stream);
                    }
                } elseif ($targetTok->text === '(') {
                    if (! $stream->skipBalanced('(', ')')) {
                        return;
                    }
                } else {
                    return;
                }

                $afterTargetOffset = $stream->currentOffset();
                $hasCtorParens = false;

                $beforeCtorCp = $stream->checkpoint();
                $stream->skipTrivia();
                if ($stream->currentText() === '(') {
                    if (! $stream->skipBalanced('(', ')')) {
                        return;
                    }
                    $hasCtorParens = true;
                } else {
                    $stream->rollback($beforeCtorCp);
                }

                $needsCtorParens = ! $hasCtorParens;
            }

            if (! self::skipWhitespaceOnly($stream)) {
                return;
            }

            $closeTok = $stream->current();
            if ($closeTok === null || $closeTok->text !== ')') {
                return;
            }

            $stream->advance();
            $stream->skipTrivia();
            $afterClose = $stream->current();

            if (! self::isDereferenceToken($afterClose)) {
                return;
            }

            $rawBeforeOpen = $stream->tokenAt($openIdx - 1);
            $openReplacement = ($rawBeforeOpen !== null && TokenStream::isIdentifierLike($rawBeforeOpen)) ? ' ' : '';

            $patches->add($openTok->pos, $openTok->pos + 1, $openReplacement);

            if ($needsCtorParens) {
                $patches->add($afterTargetOffset, $closeTok->pos + 1, '()');
            } else {
                $patches->add($closeTok->pos, $closeTok->pos + 1, '');
            }
        } finally {
            $stream->rollback($cp);
        }
    }

    private static function consumeAnonymousClassBody(TokenStream $stream): bool
    {
        $stream->skipAttributeGroups();
        $stream->skipTrivia();

        if ($stream->currentId() === \T_READONLY) {
            $stream->advance();
            $stream->skipTrivia();
        }

        if ($stream->currentId() !== \T_CLASS) {
            return false;
        }
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '(' && ! $stream->skipBalanced('(', ')')) {
            return false;
        }

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return false;
            }
            if (TokenStream::isOpenBrace($tok)) {
                return $stream->skipBalanced('{', '}');
            }
            if ($tok->text === '<') {
                TphpSyntax::skipAngles($stream);

                continue;
            }
            if ($tok->text === ';' || $tok->text === ')') {
                return false;
            }
            $stream->advance();
        }

        return false;
    }

    /**
     * Advances across `T_WHITESPACE` only, returning false if a comment or docblock is encountered.
     */
    private static function skipWhitespaceOnly(TokenStream $stream): bool
    {
        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null) {
                return false;
            }
            if ($tok->id === \T_WHITESPACE) {
                $stream->advance();

                continue;
            }

            return $tok->id !== \T_COMMENT && $tok->id !== \T_DOC_COMMENT;
        }

        return false;
    }

    private static function isAllowedPrecedingToken(?PhpToken $prev): bool
    {
        if ($prev === null) {
            return true;
        }

        if (
            isset(self::ALLOWED_PREV_TOKEN_IDS[$prev->id])
            || isset(self::ALLOWED_PREV_SINGLE_CHARS[$prev->text])
            || isset(TphpSyntax::CAST_TOKENS[$prev->id])
        ) {
            return true;
        }

        return \defined('T_PIPE') && $prev->id === \constant('T_PIPE');
    }

    private static function isDereferenceToken(?PhpToken $tok): bool
    {
        if ($tok === null) {
            return false;
        }

        return $tok->id === \T_OBJECT_OPERATOR
            || $tok->id === \T_NULLSAFE_OBJECT_OPERATOR
            || $tok->id === \T_DOUBLE_COLON
            || $tok->text === '['
            || $tok->text === '(';
    }
}
