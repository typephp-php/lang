<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\TypeAlias;

use TypePHP\Lang\Internal\Language\LspWalkerFeatureHandler;
use TypePHP\Lang\Internal\Language\WalkerContext;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * LSP walker integration for `type Alias [<T>] = Type;` declarations.
 *
 * @internal
 */
final class TypeAliasLsp implements LspWalkerFeatureHandler
{
    public static function tokenIds(): array
    {
        return [\T_STRING];
    }

    public static function keywords(): array
    {
        return ['type'];
    }

    public static function scopes(): array
    {
        return ['file', 'classlike', 'callable', 'hook'];
    }

    public function handleStatement(WalkerContext $ctx): bool
    {
        $stream = $ctx->stream();
        if (! TypeAliasSyntax::matches($stream)) {
            return false;
        }

        $stream->advance();
        $stream->skipTrivia();

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return true;
        }
        $aliasName = $nameTok->text;
        $stream->advance();
        $stream->skipTrivia();

        $prevTemplates = $ctx->templates();
        $entered = false;

        try {
            $entries = [];
            if ($stream->currentText() === '<') {
                $parsedEntries = $ctx->parseTemplateHeaderEntries();
                if ($parsedEntries !== null) {
                    $entries = $parsedEntries;
                }
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== '=') {
                return true;
            }
            $stream->advance();
            $stream->skipTrivia();

            $ctx->enterTypeAlias($aliasName, $entries);
            $entered = true;

            $ctx->parseAndInspectType(false, false);

            while (! $stream->eof() && $stream->currentText() !== ';') {
                $stream->advance();
            }
            if ($stream->currentText() === ';') {
                $stream->advance();
            }
        } finally {
            if ($entered) {
                $ctx->exitTypeAlias();
            }
            $ctx->setTemplates($prevTemplates);
        }

        return true;
    }
}
