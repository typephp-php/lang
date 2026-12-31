<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\OutParam;

use TypePHP\Lang\Internal\Language\LanguageFeature;

/**
 * Modular descriptor for `out Type &$var` parameters (lowered to `@param-out`).
 *
 * @internal
 */
final class OutParamFeature implements LanguageFeature
{
    public function name(): string
    {
        return 'out-param';
    }

    public function transpilerHandlers(): array
    {
        return [
            OutParamTranspiler::class,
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
