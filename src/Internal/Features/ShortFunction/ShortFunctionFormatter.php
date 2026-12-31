<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ShortFunction;

use PhpToken;
use TypePHP\Lang\Internal\Language\FormatterDirective;
use TypePHP\Lang\Internal\Language\FormatterFeatureHandler;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Formatter and class-member sorter integration for short method `=> expr;` bodies.
 *
 * @internal
 */
final class ShortFunctionFormatter implements FormatterFeatureHandler
{
    public function classifyStatementStart(
        PhpToken $tok,
        ?array $nextItem,
        bool $inClasslike,
    ): ?FormatterDirective {
        return null;
    }

    public function isBraceBlockClassMember(TokenStream $stream, PhpToken $first): bool
    {
        return false;
    }

    public function measureMethodBodyEnd(TokenStream $stream, PhpToken $bodyStart): ?int
    {
        if ($bodyStart->id !== \T_DOUBLE_ARROW) {
            return null;
        }

        return ShortFunctionSyntax::skipArrowExpression($stream, consumeTrailingSemicolon: true);
    }
}
