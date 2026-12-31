<?php

declare(strict_types=1);

namespace TypePHP\Lang;

use TypePHP\Lang\Exception\TranspileError;

/**
 * Result of transpiling `.tphp` source with bidirectional source mapping and optional tolerant diagnostics.
 */
final readonly class TranspileResult
{
    /**
     * @param list<TranspileError> $diagnostics
     * @param list<int> $syntheticClosureVarOffsets Source byte offsets of assignments receiving synthesized `@var \Closure` tags in LSP mode
     */
    public function __construct(
        public string $code,
        public SourceMap $sourceMap,
        public array $diagnostics = [],
        public array $syntheticClosureVarOffsets = [],
    ) {
    }

    public function hasErrors(): bool
    {
        return $this->diagnostics !== [];
    }
}
