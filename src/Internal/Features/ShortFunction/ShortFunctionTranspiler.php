<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ShortFunction;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Language\CallableBodyFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerContext;
use TypePHP\Lang\Internal\Transpiler\ClosureCaptureScanner;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;

/**
 * Lowers short function and closure expression bodies (`=> expr;` / `=> expr`)
 * to `{ return expr; }` (or `{ expr; }` for `void` / `never` / return-only types)
 * with exact 1:1 line preservation.
 *
 * @internal
 */
final class ShortFunctionTranspiler implements CallableBodyFeatureHandler
{
    public static function triggerTokenIds(): array
    {
        return [\T_DOUBLE_ARROW];
    }

    /**
     * @throws TranspileError
     */
    public function handleCallableBody(
        TranspilerContext $ctx,
        PhpToken $triggerTok,
        ?TypeExpression $parsedReturnType,
        bool $isNamed,
        ?string $methodName = null,
        bool $isAbstract = false,
    ): bool {
        if ($triggerTok->id !== \T_DOUBLE_ARROW) {
            return false;
        }

        $stream = $ctx->stream();
        $patches = $ctx->patches();
        $source = $ctx->source();
        $arrowStart = $triggerTok->pos;
        $arrowEnd = $arrowStart + \strlen($triggerTok->text);
        $hasError = false;

        if ($isNamed && $methodName !== null) {
            $lowerMethod = strtolower($methodName);
            if ($isAbstract) {
                $hasError = true;
                $ctx->reportOrThrow(new TranspileError(
                    "Abstract method '{$methodName}()' cannot declare a short function body (`=>`)",
                    $stream->sourceFile(),
                    $triggerTok->line,
                    'invalid_short_function',
                    $arrowStart,
                    $arrowEnd,
                ));
            } elseif ($ctx->currentClassKind() === 'interface') {
                $hasError = true;
                $ctx->reportOrThrow(new TranspileError(
                    "Interface method '{$methodName}()' cannot declare a short function body (`=>`)",
                    $stream->sourceFile(),
                    $triggerTok->line,
                    'invalid_short_function',
                    $arrowStart,
                    $arrowEnd,
                ));
            } elseif ($lowerMethod === '__construct' || $lowerMethod === '__destruct') {
                $hasError = true;
                $ctx->reportOrThrow(new TranspileError(
                    "Method '{$methodName}()' cannot use short function syntax (`=>`) because it cannot return a value",
                    $stream->sourceFile(),
                    $triggerTok->line,
                    'invalid_short_function',
                    $arrowStart,
                    $arrowEnd,
                ));
            }
        }

        $discardsReturnValue = $ctx->shouldDiscardShortBodyReturn($parsedReturnType);

        $lastExprEndOffset = null;
        $ctx->scanArrowBody($lastExprEndOffset);

        if ($lastExprEndOffset === null) {
            $ctx->reportOrThrow(new TranspileError(
                'Expected expression after `=>` in short function body',
                $stream->sourceFile(),
                $triggerTok->line,
                'missing_short_function_expression',
                $arrowStart,
                $arrowEnd,
            ));

            if ($isNamed && $stream->currentText() === ';') {
                $stream->advance();
            }

            return true;
        }

        if ($isNamed) {
            $semiTok = $stream->current();
            if ($semiTok === null || $semiTok->text !== ';') {
                $ctx->reportOrThrow(new TranspileError(
                    'Expected `;` at end of short function body',
                    $stream->sourceFile(),
                    $stream->currentLine(),
                    'missing_semicolon',
                    $lastExprEndOffset,
                    $lastExprEndOffset,
                ));

                return true;
            }

            if (! $hasError) {
                $nextByte = $source[$arrowEnd] ?? '';
                $hasSpace = $nextByte === '' || $nextByte === ' ' || $nextByte === "\t" || $nextByte === "\n" || $nextByte === "\r";
                $arrowReplacement = $discardsReturnValue
                    ? ($hasSpace ? '{' : '{ ')
                    : ($hasSpace ? '{ return' : '{ return ');
                $patches->add($arrowStart, $arrowEnd, $arrowReplacement);
                $patches->add($semiTok->pos, $semiTok->pos + 1, '; }');
            }
            $stream->advance();

            return true;
        }

        if (! $hasError) {
            $nextByte = $source[$arrowEnd] ?? '';
            $hasSpace = $nextByte === '' || $nextByte === ' ' || $nextByte === "\t" || $nextByte === "\n" || $nextByte === "\r";
            $arrowReplacement = $discardsReturnValue
                ? ($hasSpace ? '{' : '{ ')
                : ($hasSpace ? '{ return' : '{ return ');
            $patches->add($arrowStart, $arrowEnd, $arrowReplacement);
            $patches->add($lastExprEndOffset, $lastExprEndOffset, '; }');
        }

        return true;
    }

    /**
     * Lowers an arrow closure expression body (`=> expr`) whose return type discards values
     * (`void` / `never` / return-only) into `{ [expr]; }` with auto-captured `use (...)` variables.
     *
     * Shared by `ShortClosure` (`fn (...) => ...`) and `ShorthandGenericArrow` (`<T>(...) => ...`).
     *
     * @param list<string> $paramNames
     * @param array<string, true> $outerVars
     *
     * @throws TranspileError
     */
    public static function lowerDiscardedArrowBody(
        TranspilerContext $ctx,
        PhpToken $arrowTok,
        array $paramNames,
        array $outerVars,
        int $afterCloseParenOffset,
        ?PhpToken $fnKeywordTok = null,
    ): void {
        $stream = $ctx->stream();
        $patches = $ctx->patches();
        $source = $ctx->source();

        $captures = ClosureCaptureScanner::findCapturesInArrowExpr($stream, $paramNames, $outerVars);
        $arrowStart = $arrowTok->pos;
        $arrowEnd = $arrowStart + \strlen($arrowTok->text);

        $lastExprEndOffset = null;
        $ctx->scanArrowBody($lastExprEndOffset);

        if ($lastExprEndOffset === null) {
            $ctx->reportOrThrow(new TranspileError(
                'Expected expression after `=>` in short function body',
                $stream->sourceFile(),
                $arrowTok->line,
                'missing_short_function_expression',
                $arrowStart,
                $arrowEnd,
            ));

            return;
        }

        if ($fnKeywordTok !== null) {
            $patches->add($fnKeywordTok->pos, $fnKeywordTok->pos + \strlen($fnKeywordTok->text), 'function');
        }
        if ($captures !== []) {
            $patches->add($afterCloseParenOffset, $afterCloseParenOffset, ' use (' . implode(', ', $captures) . ')');
        }
        $nextByte = $source[$arrowEnd] ?? '';
        $hasSpace = $nextByte === '' || $nextByte === ' ' || $nextByte === "\t" || $nextByte === "\n" || $nextByte === "\r";
        $patches->add($arrowStart, $arrowEnd, $hasSpace ? '{' : '{ ');
        $patches->add($lastExprEndOffset, $lastExprEndOffset, '; }');
    }
}
