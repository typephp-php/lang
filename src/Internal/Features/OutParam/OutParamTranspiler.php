<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\OutParam;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Language\ParamModifierFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerContext;

/**
 * Strips `out` parameter modifiers, rejects invalid placements (promoted/primary constructor
 * parameters or non-by-reference parameters), and signals `@param-out` emission.
 *
 * @internal
 */
final class OutParamTranspiler implements ParamModifierFeatureHandler
{
    public static function keywords(): array
    {
        return ['out'];
    }

    /**
     * @throws TranspileError
     */
    public function consumeParamModifier(
        TranspilerContext $ctx,
        PhpToken $tok,
        bool $isPromoted,
        bool $isPrimaryConstructor,
    ): bool {
        $stream = $ctx->stream();
        if (! OutParamSyntax::matches($stream, $tok)) {
            return false;
        }

        if ($isPromoted || $isPrimaryConstructor) {
            throw new TranspileError(
                $isPrimaryConstructor
                    ? 'Primary constructor parameters cannot use `out`'
                    : 'Promoted constructor properties cannot use `out`',
                $stream->sourceFile(),
                $tok->line,
                'invalid_primary_constructor_param',
                $tok->pos,
                $tok->pos + \strlen($tok->text),
            );
        }

        $outStart = $tok->pos;
        $stream->advance();
        $stream->skipTrivia();
        $ctx->replacePreservingLines($outStart, $stream->currentOffset(), '');

        return true;
    }

    /**
     * @throws TranspileError
     */
    public function validateAfterByRef(TranspilerContext $ctx, bool $modifierActive, bool $isByRef): void
    {
        if ($modifierActive && ! $isByRef) {
            $stream = $ctx->stream();

            throw new TranspileError(
                '`out` parameter must be passed by reference (`out Type &$var`)',
                $stream->sourceFile(),
                $stream->currentLine(),
            );
        }
    }
}
