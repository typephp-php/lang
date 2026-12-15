<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Transpiler;

/**
 * Generated PHPDoc tag paired with optional source-to-tag relocation spans for IDE/LSP SourceMap resolution.
 *
 * @phpstan-type TagRelocation array{srcStart: int, srcEnd: int, tagRelStart: int, tagRelEnd: int}
 *
 * @internal
 */
final class DocblockTag
{
    /**
     * @param list<TagRelocation> $relocations
     */
    public function __construct(
        public readonly string $text,
        public readonly array $relocations = [],
    ) {
    }
}
