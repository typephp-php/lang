<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ImportType;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Language\StatementFeatureHandler;
use TypePHP\Lang\Internal\Language\TranspilerContext;
use TypePHP\Lang\Internal\Transpiler\DocblockTag;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Transpiles `import type ... from Source;` statements into hoisted `@phpstan-import-type` tags.
 *
 * @internal
 */
final class ImportTypeTranspiler implements StatementFeatureHandler
{
    public static function tokenIds(): array
    {
        return [\T_STRING];
    }

    public static function keywords(): array
    {
        return ['import'];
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
        if (! ImportTypeSyntax::matches($stream)) {
            return false;
        }

        $this->lowerImportType($ctx);

        return true;
    }

    /**
     * @throws TranspileError
     */
    private function lowerImportType(TranspilerContext $ctx): void
    {
        $stream = $ctx->stream();
        /** @var PhpToken $importTok */
        $importTok = $stream->advance();
        $startOffset = $importTok->pos;
        $startLine = $importTok->line;

        if ($ctx->scopeKind() === 'hook') {
            throw new TranspileError(
                'Type alias imports (`import type`) are not allowed inside property hooks; declare them on the enclosing class',
                $stream->sourceFile(),
                $startLine,
            );
        }

        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();

        /** @var list<array{imported: string, importedId: int, importedStart: int, importedEnd: int, importedLine: int, as: ?string, asId: ?int, asStart: ?int, asEnd: ?int, asLine: ?int}> $entries */
        $entries = [];

        if ($stream->currentText() === '{') {
            /** @var PhpToken $openBraceTok */
            $openBraceTok = $stream->advance();
            while (! $stream->eof()) {
                $stream->skipTrivia();
                if ($stream->currentText() === '}') {
                    break;
                }
                $aTok = $stream->current();
                if ($aTok === null || ! TokenStream::isIdentifierLike($aTok)) {
                    throw new TranspileError('Expected alias name inside `import type { ... }`', $stream->sourceFile(), $stream->currentLine());
                }
                $importedName = $aTok->text;
                $importedStart = $aTok->pos;
                $importedEnd = $aTok->pos + \strlen($importedName);
                $stream->advance();
                $stream->skipTrivia();

                $asName = null;
                $asStart = null;
                $asEnd = null;
                $asTok = null;
                if ($stream->currentId() === \T_AS) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $asTok = $stream->current();
                    if ($asTok === null || ! TokenStream::isIdentifierLike($asTok)) {
                        throw new TranspileError('Expected alias name after `as`', $stream->sourceFile(), $stream->currentLine());
                    }
                    $asName = $asTok->text;
                    $asStart = $asTok->pos;
                    $asEnd = $asTok->pos + \strlen($asName);
                    $stream->advance();
                    $stream->skipTrivia();
                }

                $entries[] = [
                    'imported' => $importedName,
                    'importedId' => $aTok->id,
                    'importedStart' => $importedStart,
                    'importedEnd' => $importedEnd,
                    'importedLine' => $aTok->line,
                    'as' => $asName,
                    'asId' => $asTok?->id,
                    'asStart' => $asStart,
                    'asEnd' => $asEnd,
                    'asLine' => $asTok?->line,
                ];

                if ($stream->currentText() === ',') {
                    $stream->advance();

                    continue;
                }

                break;
            }

            $closeBraceTok = $stream->current();
            if ($closeBraceTok === null || $closeBraceTok->text !== '}') {
                throw new TranspileError('Unclosed `{` in `import type`', $stream->sourceFile(), $startLine);
            }
            $stream->advance();

            if ($entries === []) {
                throw new TranspileError(
                    'Empty `import type {}` declaration must list at least one type alias',
                    $stream->sourceFile(),
                    $openBraceTok->line,
                    'empty_import_type',
                    $openBraceTok->pos,
                    $closeBraceTok->pos + 1,
                );
            }
        } else {
            $aTok = $stream->current();
            if ($aTok === null || ! TokenStream::isIdentifierLike($aTok)) {
                throw new TranspileError('Expected alias name after `import type`', $stream->sourceFile(), $stream->currentLine());
            }
            $importedName = $aTok->text;
            $importedStart = $aTok->pos;
            $importedEnd = $aTok->pos + \strlen($importedName);
            $stream->advance();
            $stream->skipTrivia();

            $asName = null;
            $asStart = null;
            $asEnd = null;
            $asTok = null;
            if ($stream->currentId() === \T_AS) {
                $stream->advance();
                $stream->skipTrivia();
                $asTok = $stream->current();
                if ($asTok === null || ! TokenStream::isIdentifierLike($asTok)) {
                    throw new TranspileError('Expected alias name after `as`', $stream->sourceFile(), $stream->currentLine());
                }
                $asName = $asTok->text;
                $asStart = $asTok->pos;
                $asEnd = $asTok->pos + \strlen($asName);
                $stream->advance();
            }

            $entries[] = [
                'imported' => $importedName,
                'importedId' => $aTok->id,
                'importedStart' => $importedStart,
                'importedEnd' => $importedEnd,
                'importedLine' => $aTok->line,
                'as' => $asName,
                'asId' => $asTok?->id,
                'asStart' => $asStart,
                'asEnd' => $asEnd,
                'asLine' => $asTok?->line,
            ];
        }

        $stream->skipTrivia();
        $fromTok = $stream->current();
        if ($fromTok === null || strtolower($fromTok->text) !== 'from') {
            throw new TranspileError('Expected `from` in `import type` declaration', $stream->sourceFile(), $stream->currentLine());
        }
        $stream->advance();
        $stream->skipTrivia();

        $sourceExpr = '';
        $sourceStart = $stream->currentOffset();
        $sourceEnd = $sourceStart;

        if ($stream->currentId() === \T_FUNCTION) {
            $stream->advance();
            $stream->skipTrivia();
            $fnTok = $stream->current();
            if ($fnTok === null || ! TokenStream::isNameToken($fnTok)) {
                throw new TranspileError('Expected function name after `from function`', $stream->sourceFile(), $stream->currentLine());
            }
            $sourceExpr = 'function ' . $fnTok->text;
            $sourceEnd = $fnTok->pos + \strlen($fnTok->text);
            $stream->advance();
        } else {
            $targetTok = $stream->current();
            if ($targetTok === null || (! TokenStream::isNameToken($targetTok) && ! TokenStream::isIdentifierLike($targetTok))) {
                throw new TranspileError('Expected class or method name after `from`', $stream->sourceFile(), $stream->currentLine());
            }
            $sourceExpr = $targetTok->text;
            $sourceStart = $targetTok->pos;
            $sourceEnd = $targetTok->pos + \strlen($targetTok->text);
            $stream->advance();

            if ($stream->peekId() === \T_DOUBLE_COLON) {
                $stream->advance();
                $methodTok = $stream->current();
                if ($methodTok === null || ! TokenStream::isIdentifierLike($methodTok)) {
                    throw new TranspileError("Expected method name after `{$sourceExpr}::`", $stream->sourceFile(), $stream->currentLine());
                }
                $sourceExpr .= '::' . $methodTok->text;
                $sourceEnd = $methodTok->pos + \strlen($methodTok->text);
                $stream->advance();
            }
        }

        $stream->skipTrivia();
        $semiTok = $stream->current();
        if ($semiTok === null || $semiTok->text !== ';') {
            throw new TranspileError('Expected `;` at end of `import type` declaration', $stream->sourceFile(), $stream->currentLine());
        }
        $endOffset = $semiTok->pos + 1;
        $stream->advance();

        $ctx->replacePreservingLines($startOffset, $endOffset, '');

        foreach ($entries as $entry) {
            $localName = $entry['as'] ?? $entry['imported'];
            $localStart = $entry['asStart'] ?? $entry['importedStart'];
            $localEnd = $entry['asEnd'] ?? $entry['importedEnd'];
            $localLine = $entry['asLine'] ?? $entry['importedLine'];
            $localId = $entry['asId'] ?? $entry['importedId'];

            if ($localId !== \T_STRING || $ctx->isReservedTypeName(strtolower($localName))) {
                $ctx->reportOrThrow(new TranspileError(
                    "Invalid type alias name '{$localName}': cannot shadow a PHP keyword or built-in type",
                    $stream->sourceFile(),
                    $localLine,
                    'invalid_type_alias_name',
                    $localStart,
                    $localEnd,
                ));

                continue;
            }

            $prefix = '@phpstan-import-type ';
            $rels = [[
                'srcStart' => $entry['importedStart'],
                'srcEnd' => $entry['importedEnd'],
                'tagRelStart' => \strlen($prefix),
                'tagRelEnd' => \strlen($prefix) + \strlen($entry['imported']),
            ]];

            $tag = $prefix . $entry['imported'] . ' from ';
            $rels[] = [
                'srcStart' => $sourceStart,
                'srcEnd' => $sourceEnd,
                'tagRelStart' => \strlen($tag),
                'tagRelEnd' => \strlen($tag) + \strlen($sourceExpr),
            ];
            $tag .= $sourceExpr;

            if ($entry['as'] !== null && $entry['asStart'] !== null && $entry['asEnd'] !== null) {
                $tag .= ' as ';
                $rels[] = [
                    'srcStart' => $entry['asStart'],
                    'srcEnd' => $entry['asEnd'],
                    'tagRelStart' => \strlen($tag),
                    'tagRelEnd' => \strlen($tag) + \strlen($entry['as']),
                ];
                $tag .= $entry['as'];
            }

            $ctx->registerImportedTypeAlias(
                $localName,
                $localLine,
                $localStart,
                $localEnd,
                new DocblockTag($tag, $rels),
            );
        }
    }
}
