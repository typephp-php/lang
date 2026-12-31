<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ShortFunction;

use TypePHP\Lang\Internal\Language\LanguageFeature;

/**
 * Modular descriptor for short function and closure expression bodies (`=> expr;` / `=> expr`).
 *
 * @internal
 */
final class ShortFunctionFeature implements LanguageFeature
{
    public function name(): string
    {
        return 'short-function';
    }

    public function transpilerHandlers(): array
    {
        return [
            ShortFunctionTranspiler::class,
        ];
    }

    public function hierarchyHandler(): ?string
    {
        return null;
    }

    public function formatterHandler(): string
    {
        return ShortFunctionFormatter::class;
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
