<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\PrimaryConstructor;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;

/**
 * Shared syntax recognizers for primary constructor headers across Transpiler, Hierarchy,
 * Formatter, and LSP tools.
 *
 * @internal
 */
final class PrimaryConstructorSyntax
{
    /**
     * Returns `true` when `$tok` is a visibility modifier mistakenly placed directly before `(`.
     */
    public static function isVisibilityBeforeOpenParen(TokenStream $stream, ?PhpToken $tok): bool
    {
        return $tok !== null
            && TphpSyntax::isVisibilityToken($tok)
            && $stream->peekSignificant(1)?->text === '(';
    }

    /**
     * Scans depth-1 declarations of a class body starting at `{` for an explicit `function __construct`.
     */
    public static function findDirectConstructorToken(TokenStream $stream): ?PhpToken
    {
        if ($stream->current() === null || ! TokenStream::isOpenBrace($stream->current())) {
            return null;
        }

        $stream->advance();
        $depth = 1;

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

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                $depth--;
                $stream->advance();

                continue;
            }

            if ($depth === 1 && $tok->id === \T_FUNCTION) {
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentText() === '&') {
                    $stream->advance();
                    $stream->skipTrivia();
                }
                $nameTok = $stream->current();
                if ($nameTok !== null && TokenStream::isIdentifierLike($nameTok) && strtolower($nameTok->text) === '__construct') {
                    return $nameTok;
                }

                continue;
            }

            $stream->advance();
        }

        return null;
    }
}
