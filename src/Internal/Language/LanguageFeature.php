<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

/**
 * Descriptor for a modular `.tphp` syntax feature.
 *
 * Returns `class-string` references so runtime JIT transpilation never autoloads
 * Formatter or LSP handler classes.
 *
 * @internal
 */
interface LanguageFeature
{
    /**
     * Stable kebab-case identifier (e.g. `'init-block'`, `'short-function'`, `'primary-constructor'`).
     */
    public function name(): string;

    /**
     * @return list<class-string<TranspilerFeatureHandler>>
     */
    public function transpilerHandlers(): array;

    /**
     * @return class-string<HierarchyFeatureHandler>|null
     */
    public function hierarchyHandler(): ?string;

    /**
     * @return class-string<FormatterFeatureHandler>|null
     */
    public function formatterHandler(): ?string;

    /**
     * @return class-string<LspWalkerFeatureHandler>|null
     */
    public function walkerHandler(): ?string;

    /**
     * @return class-string<HoverFeatureHandler>|null
     */
    public function hoverHandler(): ?string;

    /**
     * @return class-string<CompletionFeatureHandler>|null
     */
    public function completionHandler(): ?string;
}
