<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Extracts `.tphp` feature-declared class members (such as primary constructor promoted
 * properties) during `HierarchySymbolScanner` pre-scans.
 *
 * @internal
 */
interface HierarchyFeatureHandler
{
    /**
     * @param array<string, true> $classTemplates
     * @param array<string, string> $classAliases
     * @param array<string, 'untyped'|'mixed'> $invariantProps
     */
    public function extractClassMembers(
        TokenStream $stream,
        array $classTemplates,
        array $classAliases,
        array &$invariantProps,
    ): void;
}
