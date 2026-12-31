<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Formatter and class-member sorter hooks for a `.tphp` syntax feature.
 *
 * @internal
 */
interface FormatterFeatureHandler
{
    /**
     * Returns formatting state hints when `$tok` opens this feature's statement, or `null` otherwise.
     *
     * @param array{tok: PhpToken, rawIdx: int, text: string, newlinesBefore: int, spaceBefore: bool, isPipe: bool}|null $nextItem
     */
    public function classifyStatementStart(
        PhpToken $tok,
        ?array $nextItem,
        bool $inClasslike,
    ): ?FormatterDirective;

    /**
     * Returns `true` when `$first` (at the current cursor in `$stream`) starts a class member
     * belonging to this feature that ends at the matching balanced `{ ... }` block.
     */
    public function isBraceBlockClassMember(TokenStream $stream, PhpToken $first): bool;

    /**
     * If `$bodyStart` begins an alternative method body owned by this feature (e.g. `=> expr;`),
     * consumes it (including trailing `;`) and returns its end byte offset; returns `null` if
     * `$bodyStart` does not belong to this feature or is malformed.
     */
    public function measureMethodBodyEnd(TokenStream $stream, PhpToken $bodyStart): ?int;
}
