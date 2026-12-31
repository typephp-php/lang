<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ShortClosure;

use TypePHP\Lang\Internal\Language\LanguageFeature;

/**
 * Modular descriptor for multi-line auto-capturing `fn (...) { ... }` closures and
 * `void`/`never` arrow closure bodies (`fn (...): void => ...`).
 *
 * @internal
 */
final class ShortClosureFeature implements LanguageFeature
{
    public function name(): string
    {
        return 'short-closure';
    }

    public function transpilerHandlers(): array
    {
        return [
            ShortClosureTranspiler::class,
        ];
    }

    public function hierarchyHandler(): ?string
    {
        return null;
    }

    public function formatterHandler(): ?string
    {
        return null;
    }

    public function walkerHandler(): ?string
    {
        return null;
    }

    public function hoverHandler(): ?string
    {
        return null;
    }

    public function completionHandler(): ?string
    {
        return null;
    }
}
