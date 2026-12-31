<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\InitBlock;

use PhpToken;
use TypePHP\Lang\Internal\Language\FormatterDirective;
use TypePHP\Lang\Internal\Language\FormatterFeatureHandler;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Formatter and class-member sorter integration for `init { ... }` blocks.
 *
 * @internal
 */
final class InitBlockFormatter implements FormatterFeatureHandler
{
    public function classifyStatementStart(
        PhpToken $tok,
        ?array $nextItem,
        bool $inClasslike,
    ): ?FormatterDirective {
        if ($inClasslike && InitBlockSyntax::matchesNextItem($tok, $nextItem)) {
            return new FormatterDirective(pendingDeclBlock: true, forceSameLineBrace: true);
        }

        return null;
    }

    public function isBraceBlockClassMember(TokenStream $stream, PhpToken $first): bool
    {
        return InitBlockSyntax::matches($stream, $first);
    }

    public function measureMethodBodyEnd(TokenStream $stream, PhpToken $bodyStart): ?int
    {
        return null;
    }
}
