<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

/**
 * Immutable representation of a parsed .tphp type expression and its lowered native PHP 8.2+ type hint.
 *
 * @internal
 */
final class TypeExpression
{
    public function __construct(
        public readonly string $phpDocType,
        public readonly string $nativePhpType,
        public readonly bool $isRich,
        public readonly int $startOffset,
        public readonly int $endOffset,
        public readonly int $startLine,
        public readonly int $endLine,
    ) {
    }
}
