<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\TypedLocal;

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Language\LspWalkerFeatureHandler;
use TypePHP\Lang\Internal\Language\WalkerContext;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

/**
 * LSP walker integration for statement-level typed local declarations (`positive-int $x = 1;`).
 *
 * @internal
 */
final class TypedLocalLsp implements LspWalkerFeatureHandler
{
    public static function tokenIds(): array
    {
        return [];
    }

    public static function keywords(): array
    {
        return [];
    }

    public static function scopes(): array
    {
        return ['file', 'callable', 'hook'];
    }

    public function handleStatement(WalkerContext $ctx): bool
    {
        $stream = $ctx->stream();
        $firstTok = $stream->current();
        if ($firstTok === null || ! TphpSyntax::canStartTypedLocal($stream)) {
            return false;
        }

        $startCp = $stream->checkpoint();

        try {
            $localType = TypeParser::parse($stream, $ctx->templates(), $ctx->dummyAliasNatives(), false, false, true);
        } catch (TranspileError) {
            $stream->rollback($startCp);

            return false;
        }

        if ($localType === null) {
            $stream->rollback($startCp);

            return false;
        }

        if (
            TphpSyntax::isCastToken($firstTok->id)
            && $localType->endOffset === $firstTok->pos + \strlen($firstTok->text)
        ) {
            $stream->rollback($startCp);

            return false;
        }

        $stream->skipTrivia();
        $varTok = $stream->current();
        if ($varTok === null || $varTok->id !== \T_VARIABLE || $varTok->text === '$this') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $stream->skipTrivia();

        $nextText = $stream->currentText();
        if ($nextText === ';') {
            $afterCp = $stream->checkpoint();
            $ctx->reportTypeExpression($localType);
            $stream->rollback($afterCp);
            $ctx->reportTypedLocalDeclared([$varTok->text], $localType, false);

            return true;
        }

        if ($nextText === ',') {
            $afterVarsCp = $stream->checkpoint();
            /** @var list<string> $varNames */
            $varNames = [$varTok->text];
            while ($stream->currentText() === ',') {
                $stream->advance();
                $stream->skipTrivia();
                $extraVar = $stream->current();
                if ($extraVar === null || $extraVar->id !== \T_VARIABLE || $extraVar->text === '$this') {
                    $stream->rollback($startCp);

                    return false;
                }
                $varNames[] = $extraVar->text;
                $stream->advance();
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== ';') {
                $stream->rollback($startCp);

                return false;
            }

            $stream->rollback($afterVarsCp);
            $ctx->reportTypeExpression($localType);
            $stream->rollback($afterVarsCp);
            $ctx->reportTypedLocalDeclared($varNames, $localType, false);

            return true;
        }

        if ($nextText !== '=') {
            $stream->rollback($startCp);

            return false;
        }

        $stream->advance();
        $afterEqCp = $stream->checkpoint();
        $ctx->reportTypeExpression($localType);
        $stream->rollback($afterEqCp);
        $ctx->reportTypedLocalDeclared([$varTok->text], $localType, true);

        return true;
    }
}
