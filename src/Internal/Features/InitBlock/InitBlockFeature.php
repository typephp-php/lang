<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\InitBlock;

use TypePHP\Lang\Internal\Language\LanguageFeature;

/**
 * Modular descriptor for primary constructor `init { ... }` blocks.
 *
 * @internal
 */
final class InitBlockFeature implements LanguageFeature
{
    public function name(): string
    {
        return 'init-block';
    }

    public function transpilerHandlers(): array
    {
        return [
            InitBlockTranspiler::class,
        ];
    }

    public function hierarchyHandler(): ?string
    {
        return null;
    }

    public function formatterHandler(): string
    {
        return InitBlockFormatter::class;
    }

    public function walkerHandler(): string
    {
        return InitBlockLsp::class;
    }

    public function hoverHandler(): string
    {
        return InitBlockLsp::class;
    }

    public function completionHandler(): string
    {
        return InitBlockLsp::class;
    }
}
