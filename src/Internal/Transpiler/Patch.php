<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

/**
 * Immutable byte-offset replacement slice for 1-to-1 line-preserving transpilation.
 *
 * @internal
 */
final class Patch
{
    public function __construct(
        public readonly int $startOffset,
        public readonly int $endOffset,
        public readonly string $replacement,
        public readonly int $priority = 0,
    ) {
    }
}
