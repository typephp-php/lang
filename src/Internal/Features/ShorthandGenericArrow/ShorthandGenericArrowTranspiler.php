<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ShorthandGenericArrow;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Features\ShortFunction\ShortFunctionTranspiler;
use TypePHP\Lang\Internal\Language\ShorthandArrowFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerContext;
use TypePHP\Lang\Internal\Transpiler\ClosureCaptureScanner;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

/**
 * Parses shorthand `[static] <T>(T $x): T => $x` expressions and emits `/** ... *\/ fn ... => $x`
 * (or `function (...) use (...) { [expr]; }` when the return type discards values).
 *
 * @internal
 */
final class ShorthandGenericArrowTranspiler implements ShorthandArrowFeatureHandler
{
    /**
     * @throws TranspileError
     */
    public function tryProcess(
        TranspilerContext $ctx,
        ?PhpToken $staticTok,
        ?int $staticIdx,
        ?int $pendingAttrStartIdx,
        ?int $pendingAttrStartOffset,
        bool $arrowHasThisScope,
        ?string $hoistForVar = null,
        ?DocblockTag &$hoistedTag = null,
        bool &$hoistedTrackVarLine = false,
    ): bool {
        $stream = $ctx->stream();
        $cp = $stream->checkpoint();
        $openIdx = $stream->index();
        $openTok = $stream->current();
        if ($openTok === null || $openTok->text !== '<') {
            return false;
        }

        $saved = $ctx->snapshotArrowScope();
        $isTopLevelDecl = ($saved['scopeKind'] === 'file');

        /** @var list<array{name: string, nameStart: int, nameEnd: int, bound: ?string, boundStart: ?int, boundEnd: ?int, default: ?string, defaultStart: ?int, defaultEnd: ?int, line: int}> $templateParts */
        $templateParts = [];

        try {
            $tpl = $ctx->parseTemplateDeclarationList(allowVariance: false, emitPatch: false, templateParts: $templateParts);
        } catch (TranspileError) {
            $ctx->restoreArrowTemplates($saved['templates']);
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== '(') {
            $ctx->restoreArrowTemplates($saved['templates']);
            $stream->rollback($cp);

            return false;
        }

        $paramStartCp = $stream->checkpoint();
        if (! $stream->skipBalanced('(', ')')) {
            $ctx->restoreArrowTemplates($saved['templates']);
            $stream->rollback($cp);

            return false;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            $stream->skipTrivia();

            try {
                $retTest = TypeParser::parse($stream, $ctx->templates(), $ctx->aliasNativeTypes(), false, true, allowBodylessReturn: false);
            } catch (TranspileError) {
                $ctx->restoreArrowTemplates($saved['templates']);
                $stream->rollback($cp);

                return false;
            }
            if ($retTest === null) {
                $ctx->restoreArrowTemplates($saved['templates']);
                $stream->rollback($cp);

                return false;
            }
            $stream->skipTrivia();
        }

        if ($stream->currentId() !== \T_DOUBLE_ARROW) {
            $ctx->restoreArrowTemplates($saved['templates']);
            $stream->rollback($cp);

            return false;
        }

        foreach ($tpl['duplicateErrors'] as $dupError) {
            $ctx->reportOrThrow($dupError);
        }

        $ctx->beginShorthandArrowScope($arrowHasThisScope, $isTopLevelDecl);

        try {
            $stream->rollback($paramStartCp);

            $arrowTags = $tpl['tags'];
            /** @var list<bool> $paramMixedFlags */
            $paramMixedFlags = [];
            /** @var list<string> $paramNames */
            $paramNames = [];
            /** @var list<array{type: ?string, isRich: bool, isByRef: bool, isOut: bool, isVariadic: bool, hasDefault: bool, startOffset: ?int, endOffset: ?int, line: int}>|null $callableParamDocs */
            $callableParamDocs = $hoistForVar !== null ? [] : null;
            foreach ($ctx->processParameterList([], $paramMixedFlags, null, $paramNames, callableParamDocs: $callableParamDocs) as $tag) {
                $arrowTags[] = $tag;
            }
            $afterCloseParenOffset = $stream->currentOffset();

            /** @var TypeExpression|null $parsedReturnType */
            $parsedReturnType = null;
            $stream->skipTrivia();
            if ($stream->currentText() === ':') {
                $retTag = $ctx->processReturnType($parsedReturnType, false);
                if ($retTag !== null) {
                    $arrowTags[] = $retTag;
                }
            }

            if ($hoistForVar !== null) {
                $hoistedTag = $ctx->buildClosureVarSignature(
                    $hoistForVar,
                    $templateParts,
                    $callableParamDocs ?? [],
                    $parsedReturnType,
                    $isTopLevelDecl,
                    [],
                    $hoistedTrackVarLine,
                );
            }

            $docSearchIdx = $pendingAttrStartIdx ?? ($staticIdx ?? $openIdx);
            $declOffset = $pendingAttrStartOffset ?? ($staticTok !== null ? $staticTok->pos : $openTok->pos);
            $existingDoc = $stream->findPrecedingDocblock($docSearchIdx);

            $arrowIdx = $staticIdx ?? $openIdx;
            $outerScanEnd = ClosureCaptureScanner::resolveOuterScanEnd($stream, $arrowIdx);
            $outerVars = ClosureCaptureScanner::collectOuterVars(
                $stream,
                $saved['enclosingScopeStartIdx'],
                $outerScanEnd,
                $saved['inheritedOuterVars'],
            );
            $innerInherited = $outerVars;
            foreach ($paramNames as $pName) {
                $innerInherited[$pName] = true;
            }
            $stream->skipTrivia();
            $bodyStart = $stream->current();
            $ctx->enterCapturedBodyScope($stream->index() + 1, $innerInherited);

            if (
                $bodyStart !== null
                && $bodyStart->id === \T_DOUBLE_ARROW
                && $ctx->shouldDiscardShortBodyReturn($parsedReturnType)
            ) {
                ShortFunctionTranspiler::lowerDiscardedArrowBody(
                    $ctx,
                    $bodyStart,
                    $paramNames,
                    $outerVars,
                    $afterCloseParenOffset,
                );

                $fnReplacement = ($staticTok !== null && $staticTok->pos + \strlen($staticTok->text) === $openTok->pos)
                    ? ' function '
                    : 'function ';
            } else {
                $ctx->scanArrowBody();

                $fnReplacement = ($staticTok !== null && $staticTok->pos + \strlen($staticTok->text) === $openTok->pos)
                    ? ' fn '
                    : 'fn ';
            }

            if ($isTopLevelDecl) {
                $ctx->appendHoistedFileAliases($arrowTags);
            }
            $ctx->addDocblock($declOffset, $existingDoc, $arrowTags);
            $ctx->replacePreservingLines($openTok->pos, $tpl['endOffset'], $fnReplacement);

            return true;
        } finally {
            $ctx->restoreArrowScope($saved, $isTopLevelDecl);
        }
    }
}
