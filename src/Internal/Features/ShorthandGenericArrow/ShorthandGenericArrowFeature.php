<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ShorthandGenericArrow;

use TypePHP\Lang\Internal\Language\LanguageFeature;

/**
 * Modular descriptor for shorthand generic arrow functions (`[static] <T>(T $x): T => $x`).
 *
 * @internal
 */
final class ShorthandGenericArrowFeature implements LanguageFeature
{
    public function name(): string
    {
        return 'shorthand-generic-arrow';
    }

    public function transpilerHandlers(): array
    {
        return [
            ShorthandGenericArrowTranspiler::class,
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
