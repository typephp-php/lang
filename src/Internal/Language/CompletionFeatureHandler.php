<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use PhpToken;

/**
 * Completion enrichment hook for a `.tphp` syntax feature.
 *
 * @internal
 */
interface CompletionFeatureHandler
{
    /**
     * Appends contextual keyword completion tuples `[keyword, detail]`.
     *
     * @param list<array{0: string, 1: string}> $candidates
     */
    public function collectKeywords(
        string $topBlock,
        bool $canHaveInit,
        bool $hasInit,
        array &$candidates,
    ): void;

    /**
     * Returns the scope block kind opened by `$tok` (e.g. `'init'`), or `null` if unrelated.
     */
    public function classifyBlockStart(string $topBlock, PhpToken $tok, string $lowerTok): ?string;
}
