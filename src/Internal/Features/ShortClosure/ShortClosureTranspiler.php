<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ShortClosure;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Features\ShortFunction\ShortFunctionTranspiler;
use TypePHP\Lang\Internal\Language\CallableBodyFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerContext;
use TypePHP\Lang\Internal\Transpiler\ClosureCaptureScanner;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TypeExpression;

/**
 * Lowers multi-line auto-capturing `fn (...) { ... }` closures into `function (...) use (...) { ... }`
 * and delegates `void`/`never` arrow closure bodies (`fn (...): void => ...`) to
 * `ShortFunctionTranspiler::lowerDiscardedArrowBody()`.
 *
 * @internal
 */
final class ShortClosureTranspiler implements CallableBodyFeatureHandler
{
    public static function triggerTokenIds(): array
    {
        return [\ord('{')];
    }

    public function handleCallableBody(
        TranspilerContext $ctx,
        PhpToken $triggerTok,
        ?TypeExpression $parsedReturnType,
        bool $isNamed,
        ?string $methodName = null,
        bool $isAbstract = false,
    ): bool {
        return false;
    }

    /**
     * Lowers a multi-line `fn (...) { ... }` body or `void`/`never` arrow body (`fn (...): void => ...`),
     * returning `true` when the body was rewritten into a `function (...) use (...) { ... }` closure.
     *
     * @param list<string> $paramNames
     * @param array<string, true> $outerVars
     * @param array<string, true> $innerInherited
     *
     * @throws TranspileError
     */
    public static function lowerBody(
        TranspilerContext $ctx,
        PhpToken $fnTok,
        ?PhpToken $bodyStart,
        ?TypeExpression $parsedReturnType,
        array $paramNames,
        array $outerVars,
        array $innerInherited,
        int $afterCloseParenOffset,
    ): bool {
        $stream = $ctx->stream();

        if ($bodyStart !== null && TokenStream::isOpenBrace($bodyStart)) {
            $captures = ClosureCaptureScanner::findCaptures($stream, $paramNames, $outerVars);

            $patches = $ctx->patches();
            $patches->add($fnTok->pos, $fnTok->pos + \strlen($fnTok->text), 'function');
            if ($captures !== []) {
                $patches->add($afterCloseParenOffset, $afterCloseParenOffset, ' use (' . implode(', ', $captures) . ')');
            }

            $ctx->enterCapturedBodyScope($stream->index() + 1, $innerInherited);
            $stream->advance();
            $ctx->scanBlock(stopAtCloseBrace: true);

            return true;
        }

        if (
            $bodyStart !== null
            && $bodyStart->id === \T_DOUBLE_ARROW
            && $ctx->shouldDiscardShortBodyReturn($parsedReturnType)
        ) {
            $ctx->enterCapturedBodyScope($stream->index() + 1, $innerInherited);
            ShortFunctionTranspiler::lowerDiscardedArrowBody(
                $ctx,
                $bodyStart,
                $paramNames,
                $outerVars,
                $afterCloseParenOffset,
                $fnTok,
            );

            return true;
        }

        return false;
    }
}
