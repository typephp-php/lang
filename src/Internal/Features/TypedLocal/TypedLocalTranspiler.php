<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\TypedLocal;

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Language\StatementFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerContext;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

/**
 * Handles statement-level typed local declarations (`positive-int $x = 1;`, `Box<Dog> $b = emptyBox<Dog>();`).
 *
 * Registered as a fallback statement handler (`tokenIds() === []`, `keywords() === []`) so it runs
 * only after keyword/declaration dispatch inside non-classlike scopes.
 *
 * @internal
 */
final class TypedLocalTranspiler implements StatementFeatureHandler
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

    /**
     * @throws TranspileError
     */
    public function handleStatement(
        TranspilerContext $ctx,
        ?int $pendingAttrStartIdx,
        ?int $pendingAttrStartOffset,
    ): bool {
        $stream = $ctx->stream();
        $firstTok = $stream->current();
        if ($firstTok === null || ! TphpSyntax::canStartTypedLocal($stream)) {
            return false;
        }

        $startCp = $stream->checkpoint();
        $startIdx = $stream->index();
        $startOffset = $firstTok->pos;

        $unknownTypeError = null;

        try {
            $localType = TypeParser::parse($stream, $ctx->templates(), $ctx->aliasNativeTypes(), false, false, true, $unknownTypeError);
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
        $varEndOffset = $varTok->pos + \strlen($varTok->text);
        $stream->skipTrivia();

        $nextText = $stream->currentText();

        if ($nextText === ';' || $nextText === ',') {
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
                $varEndOffset = $extraVar->pos + \strlen($extraVar->text);
                $stream->advance();
                $stream->skipTrivia();
            }

            if ($stream->currentText() !== ';') {
                $stream->rollback($startCp);

                return false;
            }

            if ($unknownTypeError !== null) {
                throw $unknownTypeError;
            }
            $ctx->assertNotReturnOnlyType($localType, 'a local variable type');

            $existingDoc = $stream->findPrecedingDocblock($startIdx);
            $resolvedLocalDoc = $ctx->resolvePhpDocForCurrentScope($localType->phpDocType, $localType->startLine);
            /** @var list<DocblockTag> $tags */
            $tags = [];
            foreach ($varNames as $vName) {
                $tags[] = new DocblockTag('@var ' . $resolvedLocalDoc . ' ' . $vName, [[
                    'srcStart' => $localType->startOffset,
                    'srcEnd' => $localType->endOffset,
                    'tagRelStart' => 5,
                    'tagRelEnd' => 5 + \strlen($resolvedLocalDoc),
                ]]);
                $ctx->markTypedVar($vName);
            }

            $ctx->addDocblock($startOffset, $existingDoc, $tags);
            $ctx->replacePreservingLines($startOffset, $varEndOffset, 'null');

            return true;
        }

        if ($nextText !== '=') {
            $stream->rollback($startCp);

            return false;
        }

        if ($unknownTypeError !== null) {
            throw $unknownTypeError;
        }
        $ctx->assertNotReturnOnlyType($localType, 'a local variable type');
        $ctx->markTypedVar($varTok->text);

        $stream->advance();
        $stream->skipTrivia();

        $existingDoc = $stream->findPrecedingDocblock($startIdx);
        $ctx->replacePreservingLines($startOffset, $varTok->pos, '');

        $resolvedLocalDoc = $ctx->resolvePhpDocForCurrentScope($localType->phpDocType, $localType->startLine);

        /** @var list<DocblockTag> $tags */
        $tags = [
            new DocblockTag('@var ' . $resolvedLocalDoc . ' ' . $varTok->text, [[
                'srcStart' => $localType->startOffset,
                'srcEnd' => $localType->endOffset,
                'tagRelStart' => 5,
                'tagRelEnd' => 5 + \strlen($resolvedLocalDoc),
            ]]),
        ];

        $rhsCp = $stream->checkpoint();
        $rhsTok = $stream->current();
        if (
            $rhsTok !== null
            && (TokenStream::isNameToken($rhsTok) || $rhsTok->id === \T_VARIABLE)
            && ! ($rhsTok->id === \T_STRING && \in_array(strtolower($rhsTok->text), ['true', 'false', 'null'], true))
            && TphpSyntax::isGenericOpenToken($stream->rawPeek(1))
        ) {
            $afterRhs = $stream->rawPeek(1);
            $stream->advance();

            if ($afterRhs !== null && $afterRhs->id === \T_IS_NOT_EQUAL) {
                if ($ctx->isEmptyGenericCallArgs($rhsTok)) {
                    throw new TranspileError('Generic argument list `<>` cannot be empty', $stream->sourceFile(), $afterRhs->line);
                }
                $stream->rollback($rhsCp);
            } else {
                $genStart = $stream->currentOffset();
                $gen = null;

                try {
                    $gen = TypeParser::parseGenericArgumentList($stream, $ctx->templates(), $ctx->aliasNativeTypes(), allowVariance: false);
                } catch (TranspileError) {
                    $gen = null;
                }

                if ($gen !== null) {
                    $afterGenCp = $stream->checkpoint();
                    $stream->skipTrivia();
                    if ($stream->currentText() === '(' && ! $ctx->isFirstClassCallableParens() && $stream->skipBalanced('(', ')')) {
                        $stream->skipTrivia();
                        if ($stream->currentText() === ';') {
                            $ctx->replacePreservingLines($genStart, $gen['endOffset'], '');
                            $resolvedRhsArgs = $ctx->resolvePhpDocForCurrentScope(implode(', ', $gen['phpDocArgs']), $rhsTok->line);
                            $argsSpan = '<' . $resolvedRhsArgs . '>';
                            $tags[] = new DocblockTag('@template-bind ' . $argsSpan, [[
                                'srcStart' => $genStart,
                                'srcEnd' => $gen['endOffset'],
                                'tagRelStart' => 15,
                                'tagRelEnd' => 15 + \strlen($argsSpan),
                            ]]);
                            $stream->rollback($afterGenCp);
                        } else {
                            $stream->rollback($rhsCp);
                        }
                    } else {
                        $stream->rollback($rhsCp);
                    }
                } else {
                    $stream->rollback($rhsCp);
                }
            }
        }

        $ctx->addDocblock($startOffset, $existingDoc, $tags);

        return true;
    }
}
