<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ImportType;

use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Single source of truth for recognizing `import type ... from ...;` statements.
 *
 * @internal
 */
final class ImportTypeSyntax
{
    public static function matches(TokenStream $stream): bool
    {
        $second = $stream->peekSignificant(1);
        if ($second === null || strtolower($second->text) !== 'type') {
            return false;
        }

        $third = $stream->peekSignificant(2);

        return $third !== null && (TokenStream::isIdentifierLike($third) || $third->text === '{');
    }
}
