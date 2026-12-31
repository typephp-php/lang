<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use TypePHP\Lang\Internal\Transpiler\DocblockTag;

/**
 * Handles optional clauses appearing immediately after a callable's return type
 * (such as typestate `mutates <...>`).
 *
 * Dispatched via an O(1) lowercase keyword map inside `Transpiler::processFunctionOrMethod()`.
 *
 * @internal
 */
interface ReturnClauseFeatureHandler extends TranspilerFeatureHandler
{
    /**
     * Lowercase trigger keywords (e.g. `['mutates']`).
     *
     * @return list<string>
     */
    public static function keywords(): array;

    /**
     * Consumes the clause starting at `$ctx->stream()->current()` and returns a synthesized
     * `DocblockTag` (or `null` if nothing was emitted).
     */
    public function handleReturnClause(TranspilerContext $ctx, bool $isAllowed, int $line): ?DocblockTag;
}
