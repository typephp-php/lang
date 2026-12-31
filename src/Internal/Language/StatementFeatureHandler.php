<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

/**
 * Handles a `.tphp` syntax construct that begins at statement position inside one or more scopes.
 *
 * Dispatched via an O(1) `(keyword | tokenId)` index inside `Transpiler::scanBlock()`.
 *
 * @internal
 */
interface StatementFeatureHandler extends TranspilerFeatureHandler
{
    /**
     * Token IDs that can start this statement (e.g. `[\T_STRING]`).
     *
     * @return list<int>
     */
    public static function tokenIds(): array;

    /**
     * Lowercase keyword texts for `\T_STRING` triggers (e.g. `['init']`).
     * Return `[]` to register directly under `tokenIds()` instead of the keyword map.
     *
     * @return list<string>
     */
    public static function keywords(): array;

    /**
     * Scopes where this handler is invoked (e.g. `['file', 'classlike', 'callable', 'hook']`).
     *
     * @return list<'file'|'classlike'|'callable'|'hook'>
     */
    public static function scopes(): array;

    /**
     * Attempts to consume and transpile the construct at `$ctx->stream()->current()`.
     * Returns `true` when the construct was handled (and the cursor advanced past it),
     * or `false` to let `Transpiler` continue normal scanning.
     */
    public function handleStatement(
        TranspilerContext $ctx,
        ?int $pendingAttrStartIdx,
        ?int $pendingAttrStartOffset,
    ): bool;
}
