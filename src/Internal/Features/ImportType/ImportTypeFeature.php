<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ImportType;

use TypePHP\Lang\Internal\Language\LanguageFeature;

/**
 * Modular descriptor for `import type ... from Source;` statements.
 *
 * @internal
 */
final class ImportTypeFeature implements LanguageFeature
{
    public function name(): string
    {
        return 'import-type';
    }

    public function transpilerHandlers(): array
    {
        return [
            ImportTypeTranspiler::class,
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
        return ImportTypeLsp::class;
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
