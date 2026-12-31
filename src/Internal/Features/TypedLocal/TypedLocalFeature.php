<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\TypedLocal;

use TypePHP\Lang\Internal\Language\LanguageFeature;

/**
 * Modular descriptor for statement-level typed local declarations (`positive-int $x = 1;`).
 *
 * @internal
 */
final class TypedLocalFeature implements LanguageFeature
{
    public function name(): string
    {
        return 'typed-local';
    }

    public function transpilerHandlers(): array
    {
        return [
            TypedLocalTranspiler::class,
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

    public function walkerHandler(): string
    {
        return TypedLocalLsp::class;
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
