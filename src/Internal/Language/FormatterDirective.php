<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

/**
 * Formatting hints returned by a `FormatterFeatureHandler` for a recognized syntax construct.
 *
 * @internal
 */
final readonly class FormatterDirective
{
    public function __construct(
        public bool $pendingDeclBlock = false,
        public bool $forceSameLineBrace = false,
    ) {
    }
}
