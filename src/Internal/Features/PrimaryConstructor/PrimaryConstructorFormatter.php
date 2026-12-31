<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\PrimaryConstructor;

use PhpToken;
use TypePHP\Lang\Internal\Language\FormatterDirective;
use TypePHP\Lang\Internal\Language\FormatterFeatureHandler;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Shared `primary_constructor_brace` formatting policy used by `Formatter` and `LineWrapper`.
 *
 * @internal
 */
final class PrimaryConstructorFormatter implements FormatterFeatureHandler
{
    public static function shouldMoveBraceToNewLineOnInheritance(string $braceOption): bool
    {
        return $braceOption !== 'same_line';
    }

    public static function shouldForceNewLineBrace(string $braceOption): bool
    {
        return $braceOption === 'new_line';
    }

    public static function shouldStopBeforeInheritance(string $braceOption): bool
    {
        return $braceOption === 'auto';
    }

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
        return null;
    }
}
