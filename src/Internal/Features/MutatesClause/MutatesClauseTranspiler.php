<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\MutatesClause;

use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Language\ReturnClauseFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerContext;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

/**
 * Lowers `mutates <...>` / `mutates Type` clauses into `@phpstan-self-out` docblock tags.
 *
 * @internal
 */
final class MutatesClauseTranspiler implements ReturnClauseFeatureHandler
{
    public static function keywords(): array
    {
        return ['mutates'];
    }

    /**
     * @throws TranspileError
     */
    public function handleReturnClause(TranspilerContext $ctx, bool $isAllowed, int $line): DocblockTag
    {
        $stream = $ctx->stream();

        if (! $isAllowed) {
            throw new TranspileError('`mutates` is only allowed on non-static instance methods', $stream->sourceFile(), $line);
        }

        $stripStart = $stream->currentOffset();
        $prevTok = $stream->rawPeek(-1);
        if ($prevTok !== null && $prevTok->id === \T_WHITESPACE && ! str_contains($prevTok->text, "\n")) {
            $stripStart = $prevTok->pos;
        }

        $stream->advance();
        $stream->skipTrivia();

        if (TphpSyntax::isGenericOpenToken($stream->current())) {
            $genStart = $stream->currentOffset();
            $gen = TypeParser::parseGenericArgumentList($stream, $ctx->templates(), $ctx->aliasNativeTypes(), allowVariance: false);
            $ctx->recordUsedFileAliases(implode(', ', $gen['phpDocArgs']));
            $ctx->replacePreservingLines($stripStart, $gen['endOffset'], '');
            $argsSpan = '<' . implode(', ', $gen['phpDocArgs']) . '>';
            $prefix = '@phpstan-self-out self';

            return new DocblockTag($prefix . $argsSpan, [[
                'srcStart' => $genStart,
                'srcEnd' => $gen['endOffset'],
                'tagRelStart' => \strlen($prefix),
                'tagRelEnd' => \strlen($prefix) + \strlen($argsSpan),
            ]]);
        }

        $expr = TypeParser::parse($stream, $ctx->templates(), $ctx->aliasNativeTypes(), isProperty: false, isReturn: true);
        if ($expr === null) {
            throw new TranspileError('Expected `<...>` or type expression after `mutates`', $stream->sourceFile(), $line);
        }

        $ctx->recordUsedFileAliases($expr->phpDocType);
        $ctx->replacePreservingLines($stripStart, $expr->endOffset, '');
        $prefix = '@phpstan-self-out ';

        return new DocblockTag($prefix . $expr->phpDocType, [[
            'srcStart' => $expr->startOffset,
            'srcEnd' => $expr->endOffset,
            'tagRelStart' => \strlen($prefix),
            'tagRelEnd' => \strlen($prefix) + \strlen($expr->phpDocType),
        ]]);
    }
}
