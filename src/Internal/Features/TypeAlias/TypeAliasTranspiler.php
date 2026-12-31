<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\TypeAlias;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Language\StatementFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerContext;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

/**
 * Transpiles `type Alias [<T>] = Type;` declarations into hoisted `@phpstan-type` tags
 * and rejects `export type ...`.
 *
 * @internal
 */
final class TypeAliasTranspiler implements StatementFeatureHandler
{
    public static function tokenIds(): array
    {
        return [\T_STRING];
    }

    public static function keywords(): array
    {
        return ['type', 'export'];
    }

    public static function scopes(): array
    {
        return ['file', 'classlike', 'callable', 'hook'];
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
        $tok = $stream->current();
        if ($tok === null || $tok->id !== \T_STRING) {
            return false;
        }

        $lower = strtolower($tok->text);
        if ($lower === 'export') {
            $second = $stream->peekSignificant(1);
            $third = $stream->peekSignificant(2);
            $fourth = $stream->peekSignificant(3);
            if (
                $second !== null
                && $second->id === \T_STRING
                && strtolower($second->text) === 'type'
                && $third !== null
                && TokenStream::isIdentifierLike($third)
                && $fourth !== null
                && ($fourth->text === '=' || TphpSyntax::isGenericOpenToken($fourth))
            ) {
                throw new TranspileError(
                    "Remove `export` before `type {$third->text}`; `.tphp` type aliases are automatically importable via `import type`",
                    $stream->sourceFile(),
                    $tok->line,
                    'export_type_not_supported',
                    $tok->pos,
                    $tok->pos + \strlen($tok->text),
                );
            }

            return false;
        }

        if ($lower !== 'type' || ! TypeAliasSyntax::matches($stream)) {
            return false;
        }

        $this->lowerTypeAlias($ctx);

        return true;
    }

    /**
     * @throws TranspileError
     */
    private function lowerTypeAlias(TranspilerContext $ctx): void
    {
        $stream = $ctx->stream();
        /** @var PhpToken $kwTok */
        $kwTok = $stream->advance();
        $startOffset = $kwTok->pos;
        $startLine = $kwTok->line;

        if ($ctx->scopeKind() === 'hook') {
            throw new TranspileError(
                'Type alias declarations (`type`) are not allowed inside property hooks; declare them on the enclosing class',
                $stream->sourceFile(),
                $startLine,
            );
        }

        $stream->skipTrivia();
        $nameTok = $stream->current();
        if ($nameTok === null || $nameTok->id !== \T_STRING || $ctx->isReservedTypeName(strtolower($nameTok->text))) {
            throw new TranspileError(
                $nameTok !== null && TokenStream::isIdentifierLike($nameTok)
                    ? "Invalid type alias name '{$nameTok->text}': cannot shadow a PHP keyword or built-in type"
                    : 'Expected alias name after `type`',
                $stream->sourceFile(),
                $nameTok !== null ? $nameTok->line : $startLine,
            );
        }
        $aliasName = $nameTok->text;
        $aliasStart = $nameTok->pos;
        $aliasEnd = $nameTok->pos + \strlen($aliasName);
        $stream->advance();
        $stream->skipTrivia();

        $localTemplates = $ctx->templates();
        $templateSuffix = '';
        $isGenericAlias = false;

        if (TphpSyntax::isGenericOpenToken($stream->current())) {
            $isGenericAlias = true;
            $tpl = $ctx->parseAliasTemplateHeader($localTemplates);
            $templateSuffix = '<' . implode(', ', $tpl) . '>';
            $stream->skipTrivia();
        }

        if ($stream->currentText() !== '=') {
            throw new TranspileError("Expected `=` in `type {$aliasName}` declaration", $stream->sourceFile(), $stream->currentLine());
        }
        $stream->advance();
        $stream->skipTrivia();

        $localAliases = $ctx->aliasNativeTypes();
        $localAliases[$aliasName] = 'mixed';

        $rhs = TypeParser::parse($stream, $localTemplates, $localAliases);
        if ($rhs === null) {
            throw new TranspileError("Expected type expression after `type {$aliasName} =`", $stream->sourceFile(), $stream->currentLine());
        }

        if (trim($rhs->phpDocType, " \t()") === '*') {
            throw new TranspileError(
                "Wildcard '*' is only valid inside generic type arguments (e.g. Map<string, *>)",
                $stream->sourceFile(),
                $rhs->startLine,
            );
        }

        if (
            $ctx->scopeKind() !== 'classlike'
            && ! $ctx->hasThisScope()
            && TypeAliasSyntax::containsThisType($rhs->phpDocType)
        ) {
            throw new TranspileError(
                "'\$this' cannot be used in a type alias outside a class or instance method scope",
                $stream->sourceFile(),
                $rhs->startLine,
            );
        }

        $stream->skipTrivia();
        $semiTok = $stream->current();
        if ($semiTok === null || $semiTok->text !== ';') {
            throw new TranspileError("Expected `;` at end of `type {$aliasName}` declaration", $stream->sourceFile(), $stream->currentLine());
        }
        $endOffset = $semiTok->pos + 1;
        $stream->advance();

        $ctx->replacePreservingLines($startOffset, $endOffset, '');

        $tagPrefix = '@phpstan-type ';
        $rhsPrefix = $tagPrefix . $aliasName . $templateSuffix . ' ';
        $tag = new DocblockTag($rhsPrefix . $rhs->phpDocType, [
            [
                'srcStart' => $aliasStart,
                'srcEnd' => $aliasEnd,
                'tagRelStart' => \strlen($tagPrefix),
                'tagRelEnd' => \strlen($tagPrefix) + \strlen($aliasName),
            ],
            [
                'srcStart' => $rhs->startOffset,
                'srcEnd' => $rhs->endOffset,
                'tagRelStart' => \strlen($rhsPrefix),
                'tagRelEnd' => \strlen($rhsPrefix) + \strlen($rhs->phpDocType),
            ],
        ]);

        $ctx->registerTypeAlias(
            $aliasName,
            $nameTok->line,
            $aliasStart,
            $aliasEnd,
            $rhs->phpDocType,
            $isGenericAlias ? 'mixed' : $rhs->nativePhpType,
            $isGenericAlias,
            $localTemplates,
            $tag,
        );
    }
}
