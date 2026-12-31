<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use PhpToken;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;

/**
 * Handles shorthand generic arrow expressions (`[static] <T>(T $x): T => $x`).
 *
 * @internal
 */
interface ShorthandArrowFeatureHandler extends TranspilerFeatureHandler
{
    /**
     * Attempts to parse and lower a shorthand generic arrow expression starting at `<`.
     */
    public function tryProcess(
        TranspilerContext $ctx,
        ?PhpToken $staticTok,
        ?int $staticIdx,
        ?int $pendingAttrStartIdx,
        ?int $pendingAttrStartOffset,
        bool $arrowHasThisScope,
        ?string $hoistForVar = null,
        ?DocblockTag &$hoistedTag = null,
        bool &$hoistedTrackVarLine = false,
    ): bool;
}
