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
final readonly class Patch
{
    /**
     * @param list<RelativeRelocation> $relocations
     */
    public function __construct(
        public int $startOffset,
        public int $endOffset,
        public string $replacement,
        public int $priority = 0,
        public array $relocations = [],
    ) {
    }
}
