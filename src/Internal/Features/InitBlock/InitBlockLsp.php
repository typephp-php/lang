<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\InitBlock;

use PhpToken;
use TypePHP\Lang\Internal\Language\CompletionFeatureHandler;
use TypePHP\Lang\Internal\Language\HoverFeatureHandler;
use TypePHP\Lang\Internal\Language\LspWalkerFeatureHandler;
use TypePHP\Lang\Internal\Language\WalkerContext;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * LSP walker, hover, and completion integration for `init { ... }` blocks.
 *
 * @internal
 */
final class InitBlockLsp implements LspWalkerFeatureHandler, HoverFeatureHandler, CompletionFeatureHandler
{
    public static function tokenIds(): array
    {
        return [\T_STRING];
    }

    public static function keywords(): array
    {
        return ['init'];
    }

    public static function scopes(): array
    {
        return ['classlike'];
    }

    public function handleStatement(WalkerContext $ctx): bool
    {
        $stream = $ctx->stream();
        if (! InitBlockSyntax::matches($stream)) {
            return false;
        }

        $doc = $stream->findPrecedingDocblock($stream->index());
        $stream->advance();
        $stream->skipTrivia();

        $openBrace = $stream->current();
        if ($openBrace === null || ! TokenStream::isOpenBrace($openBrace)) {
            return true;
        }

        $ctx->runInInitBlockScope($doc);

        return true;
    }

    public function inspectClassMember(
        TokenStream $stream,
        ?int $pendingAttrIdx,
        array &$methods,
    ): bool {
        if (! InitBlockSyntax::matches($stream)) {
            return false;
        }

        $docSearchIdx = $pendingAttrIdx ?? $stream->index();
        $initDoc = $stream->findPrecedingDocblock($docSearchIdx);

        if (
            $initDoc !== null
            && isset($methods['__construct'])
            && $methods['__construct']['docText'] === null
        ) {
            $methods['__construct']['docText'] = $initDoc->text;
        }

        $stream->advance();
        $stream->skipTrivia();
        if ($stream->current()?->id === \ord('{')) {
            $stream->skipBalanced('{', '}');
        }

        return true;
    }

    public function collectKeywords(
        string $topBlock,
        bool $canHaveInit,
        bool $hasInit,
        array &$candidates,
    ): void {
        if ($topBlock === 'classlike' && $canHaveInit && ! $hasInit) {
            $candidates[] = ['init', 'TypePHP primary constructor initializer'];
        }
    }

    public function classifyBlockStart(string $topBlock, PhpToken $tok, string $lowerTok): ?string
    {
        if ($topBlock === 'classlike' && $tok->id === \T_STRING && $lowerTok === 'init') {
            return 'init';
        }

        return null;
    }
}
