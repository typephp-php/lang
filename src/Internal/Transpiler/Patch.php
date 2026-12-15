<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

/**
 * Immutable byte-offset replacement slice for 1-to-1 line-preserving transpilation
 * with optional relative relocation spans for IDE/LSP source mapping.
 *
 * @phpstan-type RelativeRelocation array{srcStart: int, srcEnd: int, relGenStart: int, relGenEnd: int}
 *
 * @internal
 */
final class Patch
{
    /**
     * @param list<RelativeRelocation> $relocations
     */
    public function __construct(
        public readonly int $startOffset,
        public readonly int $endOffset,
        public readonly string $replacement,
        public readonly int $priority = 0,
        public readonly array $relocations = [],
    ) {
    }
}
