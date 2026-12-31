<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\MutatesClause;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Single source of truth for recognizing typestate `mutates` clauses.
 *
 * @internal
 */
final class MutatesClauseSyntax
{
    /**
     * @phpstan-assert-if-true PhpToken $tok
     */
    public static function matches(?PhpToken $tok): bool
    {
        return $tok !== null
            && TokenStream::isIdentifierLike($tok)
            && strtolower($tok->text) === 'mutates';
    }
}
