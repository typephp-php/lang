<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use PhpToken;

/**
 * Handles optional parameter modifiers appearing before a parameter's type hint
 * (such as `out Type &$var`).
 *
 * Dispatched via an O(1) lowercase keyword map inside `Transpiler::processParameterList()`.
 *
 * @internal
 */
interface ParamModifierFeatureHandler extends TranspilerFeatureHandler
{
    /**
     * Lowercase trigger keywords (e.g. `['out']`).
     *
     * @return list<string>
     */
    public static function keywords(): array;

    /**
     * Attempts to consume the parameter modifier at `$tok`.
     * Returns `true` when the modifier was active and stripped from output.
     */
    public function consumeParamModifier(
        TranspilerContext $ctx,
        PhpToken $tok,
        bool $isPromoted,
        bool $isPrimaryConstructor,
    ): bool;

    /**
     * Runs semantic validation after the parameter's `&` by-reference sigil is parsed.
     */
    public function validateAfterByRef(TranspilerContext $ctx, bool $modifierActive, bool $isByRef): void;
}
