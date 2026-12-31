<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\OutParam;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Single source of truth for recognizing `out` parameter modifiers.
 *
 * @internal
 */
final class OutParamSyntax
{
    public static function matches(TokenStream $stream, ?PhpToken $tok = null): bool
    {
        $tok ??= $stream->current();
        if ($tok === null || ! TokenStream::isIdentifierLike($tok) || strtolower($tok->text) !== 'out') {
            return false;
        }

        $afterOut = $stream->peekSignificant(1);

        return $afterOut !== null && $afterOut->id !== \T_VARIABLE && $afterOut->text !== '=';
    }
}
