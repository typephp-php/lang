<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\PrimaryConstructor;

use TypePHP\Lang\Internal\Language\TranspilerContext;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;

/**
 * Transient per-class state handed from `PrimaryConstructor` to `InitBlock` when lowering
 * a primary constructor together with an `init { ... }` body.
 *
 * @phpstan-import-type RelocatedSlice from TranspilerContext
 *
 * @internal
 */
final class PrimaryConstructorState
{
    /**
     * @param list<DocblockTag> $ctorTags
     * @param list<string> $ctorParamNames
     * @param array<string, true> $ctorTypedVars
     * @param RelocatedSlice $relocatedParams
     * @param RelocatedSlice|null $relocatedParentArgs
     */
    public function __construct(
        public readonly array $ctorTags,
        public readonly array $ctorParamNames,
        public readonly array $ctorTypedVars,
        public readonly array $relocatedParams,
        public readonly ?array $relocatedParentArgs,
        public bool $emitted = false,
    ) {
    }
}
