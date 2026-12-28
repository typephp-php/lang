<?php

declare(strict_types=1);

namespace TypePHP\Lang;

use TypePHP\Lang\Exception\TranspileError;

/**
 * Result of transpiling `.tphp` source with bidirectional source mapping and optional tolerant diagnostics.
 */
final class TranspileResult
{
    /**
     * @param list<TranspileError> $diagnostics
     * @param list<int> $syntheticClosureVarOffsets Source byte offsets of assignments receiving synthesized `@var \Closure` tags in LSP mode
     */
    public function __construct(
        public readonly string $code,
        public readonly SourceMap $sourceMap,
        public readonly array $diagnostics = [],
        public readonly array $syntheticClosureVarOffsets = [],
    ) {
    }

    public function hasErrors(): bool
    {
        return $this->diagnostics !== [];
    }
}
