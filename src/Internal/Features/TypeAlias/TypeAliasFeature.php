<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\TypeAlias;

use TypePHP\Lang\Internal\Language\LanguageFeature;

/**
 * Modular descriptor for `type Alias [<T>] = Type;` declarations (and `export type` rejection).
 *
 * @internal
 */
final class TypeAliasFeature implements LanguageFeature
{
    public function name(): string
    {
        return 'type-alias';
    }

    public function transpilerHandlers(): array
    {
        return [
            TypeAliasTranspiler::class,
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
        return TypeAliasLsp::class;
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
