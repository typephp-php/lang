<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

/**
 * Statement-level walker hook shared by LSP analyzers extending `TphpWalker`
 * (`GenericArityChecker`, `UnusedTemplateChecker`, `TphpStructureChecker`).
 *
 * @internal
 */
interface LspWalkerFeatureHandler
{
    /**
     * Token IDs that can start this statement (e.g. `[\T_STRING]`).
     *
     * @return list<int>
     */
    public static function tokenIds(): array;

    /**
     * Lowercase keyword texts for `\T_STRING` triggers (e.g. `['init']`).
     * Return `[]` to register directly under `tokenIds()`.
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
     * Walks the construct starting at `$ctx->stream()->current()`.
     * Returns `true` if handled, or `false` to continue normal scanning.
     */
    public function handleStatement(WalkerContext $ctx): bool;
}
