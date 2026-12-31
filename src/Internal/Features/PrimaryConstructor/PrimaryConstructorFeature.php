<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\PrimaryConstructor;

use TypePHP\Lang\Internal\Language\LanguageFeature;

/**
 * Modular descriptor for primary constructor syntax (`class Foo(public int $x) : Parent($x) {}`).
 *
 * @internal
 */
final class PrimaryConstructorFeature implements LanguageFeature
{
    public const string STATE_KEY = 'primary_constructor';

    public function name(): string
    {
        return 'primary-constructor';
    }

    public function transpilerHandlers(): array
    {
        return [
            PrimaryConstructorTranspiler::class,
        ];
    }

    public function hierarchyHandler(): string
    {
        return PrimaryConstructorHierarchy::class;
    }

    public function formatterHandler(): string
    {
        return PrimaryConstructorFormatter::class;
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
