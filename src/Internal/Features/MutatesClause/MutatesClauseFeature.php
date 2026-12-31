<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\MutatesClause;

use TypePHP\Lang\Internal\Language\LanguageFeature;

/**
 * Modular descriptor for typestate `mutates <...>` / `mutates Type` clauses on instance methods.
 *
 * @internal
 */
final class MutatesClauseFeature implements LanguageFeature
{
    public function name(): string
    {
        return 'mutates-clause';
    }

    public function transpilerHandlers(): array
    {
        return [
            MutatesClauseTranspiler::class,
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
