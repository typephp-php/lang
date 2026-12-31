<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ShortFunction;

use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Single source of truth for scanning short function/method `=> expr` bodies across
 * Transpiler, Formatter, Sorters, and LSP HoverEnricher.
 *
 * @internal
 */
final class ShortFunctionSyntax
{
    /**
     * Skips a `=> expr` arrow body starting at `T_DOUBLE_ARROW`.
     *
     * When `$consumeTrailingSemicolon` is `true`, requires and consumes the terminating `;`
     * and returns its end byte offset (or `null` if missing). Otherwise stops right before
     * the terminating delimiter and returns the end byte offset of the last expression token.
     */
    public static function skipArrowExpression(TokenStream $stream, bool $consumeTrailingSemicolon = false): ?int
    {
        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            return null;
        }

        $stream->advance();
        $paren = 0;
        $bracket = 0;
        $brace = 0;
        $ternary = 0;
        $lastEnd = $stream->currentOffset();

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return $consumeTrailingSemicolon ? null : $lastEnd;
            }

            if ($tok->id === \T_ENCAPSED_AND_WHITESPACE) {
                $stream->advance();
                $lastEnd = $tok->pos + \strlen($tok->text);

                continue;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();
                $lastEnd = $stream->currentOffset();

                continue;
            }

            if (
                $paren === 0
                && $bracket === 0
                && $brace === 0
                && (
                    $tok->text === ';'
                    || $tok->text === ','
                    || $tok->text === ')'
                    || $tok->text === ']'
                    || ($tok->text === ':' && $ternary === 0)
                    || TokenStream::isCloseBrace($tok)
                    || $tok->id === \T_CLOSE_TAG
                )
            ) {
                if ($consumeTrailingSemicolon) {
                    if ($tok->text !== ';') {
                        return null;
                    }
                    $stream->advance();

                    return $tok->pos + 1;
                }

                return $lastEnd;
            }

            if ($tok->text === '(') {
                $paren++;
            } elseif ($tok->text === ')' && $paren > 0) {
                $paren--;
            } elseif ($tok->text === '[') {
                $bracket++;
            } elseif ($tok->text === ']' && $bracket > 0) {
                $bracket--;
            } elseif (TokenStream::isOpenBrace($tok)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($tok) && $brace > 0) {
                $brace--;
            } elseif ($paren === 0 && $bracket === 0 && $brace === 0 && $tok->text === '?') {
                $ternary++;
            } elseif ($paren === 0 && $bracket === 0 && $brace === 0 && $tok->text === ':' && $ternary > 0) {
                $ternary--;
            }

            $stream->advance();
            $lastEnd = $tok->pos + \strlen($tok->text);
        }

        return $consumeTrailingSemicolon ? null : $lastEnd;
    }
}
