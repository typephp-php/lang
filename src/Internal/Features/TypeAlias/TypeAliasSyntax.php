<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\TypeAlias;

use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;

/**
 * Single source of truth for recognizing `type Alias [<T>] = ...;` declarations.
 *
 * @internal
 */
final class TypeAliasSyntax
{
    public static function matches(TokenStream $stream): bool
    {
        $second = $stream->peekSignificant(1);
        if ($second === null || ! TokenStream::isIdentifierLike($second)) {
            return false;
        }

        $third = $stream->peekSignificant(2);

        return $third !== null && ($third->text === '=' || TphpSyntax::isGenericOpenToken($third));
    }

    /**
     * Returns `true` when `$phpDoc` contains an unquoted `$this` type reference.
     */
    public static function containsThisType(string $phpDoc): bool
    {
        if (! str_contains($phpDoc, '$this')) {
            return false;
        }

        $len = \strlen($phpDoc);
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $phpDoc[$i];

            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;

                continue;
            }

            if ($ch === '$' && substr($phpDoc, $i, 5) === '$this') {
                $after = $i + 5 < $len ? $phpDoc[$i + 5] : '';
                if ($after === '' || (! ctype_alnum($after) && $after !== '_' && \ord($after) < 128)) {
                    return true;
                }
            }
        }

        return false;
    }
}
