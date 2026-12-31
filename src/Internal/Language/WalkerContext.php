<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Language;

use PhpToken;
use TypePHP\Lang\Internal\Lsp\TphpWalker;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Lightweight per-walk facade exposing `TphpWalker` operations to `LspWalkerFeatureHandler`s.
 *
 * @internal
 */
final readonly class WalkerContext
{
    public function __construct(
        private TphpWalker $walker,
    ) {
    }

    public function stream(): TokenStream
    {
        return $this->walker->internalStream();
    }

    /**
     * @return 'file'|'classlike'|'callable'|'hook'
     */
    public function scopeKind(): string
    {
        return $this->walker->internalScopeKind();
    }

    public function runInInitBlockScope(?PhpToken $precedingDoc): void
    {
        $this->walker->internalRunInInitBlockScope($precedingDoc);
    }
}
