<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use TypePHP\Lang\Internal\Lsp\HoverEnricher;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Hover enrichment hook for a `.tphp` syntax feature.
 *
 * @phpstan-import-type MethodDecl from HoverEnricher
 *
 * @internal
 */
interface HoverFeatureHandler
{
    /**
     * Inspects a depth-1 class member at `$stream->current()`.
     * Returns `true` if the member belonged to this feature (and cursor was advanced past it).
     *
     * @param array<string, MethodDecl> $methods
     */
    public function inspectClassMember(
        TokenStream $stream,
        ?int $pendingAttrIdx,
        array &$methods,
    ): bool;
}
