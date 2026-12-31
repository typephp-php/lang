<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

/**
 * Immutable representation of a parsed .tphp type expression and its lowered native PHP 8.2+ type hint.
 *
 * @internal
 */
final readonly class TypeExpression
{
    public function __construct(
        public string $phpDocType,
        public string $nativePhpType,
        public bool $isRich,
        public int $startOffset,
        public int $endOffset,
        public int $startLine,
        public int $endLine,
    ) {
    }
}
