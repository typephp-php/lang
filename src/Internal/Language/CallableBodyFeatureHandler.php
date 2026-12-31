<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;

/**
 * Handles an alternative callable body syntax (e.g. short function `=> expr;`).
 *
 * Dispatched via an O(1) trigger token ID map after a callable signature is parsed.
 *
 * @internal
 */
interface CallableBodyFeatureHandler extends TranspilerFeatureHandler
{
    /**
     * Trigger token IDs immediately following a callable signature (e.g. `[\T_DOUBLE_ARROW]`).
     *
     * @return list<int>
     */
    public static function triggerTokenIds(): array;

    /**
     * Consumes and transpiles the callable body beginning at `$triggerTok`.
     * Returns `true` if handled, or `false` to fall through.
     */
    public function handleCallableBody(
        TranspilerContext $ctx,
        PhpToken $triggerTok,
        ?TypeExpression $parsedReturnType,
        bool $isNamed,
        ?string $methodName = null,
        bool $isAbstract = false,
    ): bool;
}
