<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Features\ImportType;

use TypePHP\Lang\Internal\Language\LspWalkerFeatureHandler;
use TypePHP\Lang\Internal\Language\WalkerContext;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * LSP walker integration for `import type ... from Source;` statements.
 *
 * @internal
 */
final class ImportTypeLsp implements LspWalkerFeatureHandler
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

    public function handleStatement(WalkerContext $ctx): bool
    {
        $stream = $ctx->stream();
        if (! ImportTypeSyntax::matches($stream)) {
            return false;
        }

        $stream->advance();
        $stream->skipTrivia();
        $stream->advance();
        $stream->skipTrivia();

        /** @var list<string> $localNames */
        $localNames = [];
        /** @var list<array{importedName: string, importedStart: int, importedEnd: int, localName: string, localStart: int, localEnd: int}> $entries */
        $entries = [];

        if ($stream->currentText() === '{') {
            $stream->advance();
            while (! $stream->eof() && $stream->currentText() !== '}') {
                $t = $stream->current();
                if ($t !== null && TokenStream::isIdentifierLike($t)) {
                    $importedName = $t->text;
                    $importedStart = $t->pos;
                    $importedEnd = $importedStart + \strlen($importedName);
                    $localName = $importedName;
                    $localStart = $importedStart;
                    $localEnd = $importedEnd;
                    $stream->advance();
                    $stream->skipTrivia();
                    if ($stream->currentId() === \T_AS) {
                        $stream->advance();
                        $stream->skipTrivia();
                        $as = $stream->current();
                        if ($as !== null && TokenStream::isIdentifierLike($as)) {
                            $localName = $as->text;
                            $localStart = $as->pos;
                            $localEnd = $localStart + \strlen($localName);
                            $stream->advance();
                        }
                    }
                    $localNames[] = $localName;
                    $entries[] = [
                        'importedName' => $importedName,
                        'importedStart' => $importedStart,
                        'importedEnd' => $importedEnd,
                        'localName' => $localName,
                        'localStart' => $localStart,
                        'localEnd' => $localEnd,
                    ];

                    continue;
                }
                $stream->advance();
            }
            if ($stream->currentText() === '}') {
                $stream->advance();
            }
        } else {
            $t = $stream->current();
            if ($t !== null && TokenStream::isIdentifierLike($t)) {
                $importedName = $t->text;
                $importedStart = $t->pos;
                $importedEnd = $importedStart + \strlen($importedName);
                $localName = $importedName;
                $localStart = $importedStart;
                $localEnd = $importedEnd;
                $stream->advance();
                $stream->skipTrivia();
                if ($stream->currentId() === \T_AS) {
                    $stream->advance();
                    $stream->skipTrivia();
                    $as = $stream->current();
                    if ($as !== null && TokenStream::isIdentifierLike($as)) {
                        $localName = $as->text;
                        $localStart = $as->pos;
                        $localEnd = $localStart + \strlen($localName);
                        $stream->advance();
                    }
                }
                $localNames[] = $localName;
                $entries[] = [
                    'importedName' => $importedName,
                    'importedStart' => $importedStart,
                    'importedEnd' => $importedEnd,
                    'localName' => $localName,
                    'localStart' => $localStart,
                    'localEnd' => $localEnd,
                ];
            }
        }

        $sourceKind = null;
        $rawTarget = null;
        $memberName = null;
        $sourceStart = 0;
        $sourceEnd = 0;

        $stream->skipTrivia();
        $fromTok = $stream->current();
        if ($fromTok !== null && strtolower($fromTok->text) === 'from') {
            $stream->advance();
            $stream->skipTrivia();

            if ($stream->currentId() === \T_FUNCTION) {
                $stream->advance();
                $stream->skipTrivia();
                $fnTok = $stream->current();
                if ($fnTok !== null && (TokenStream::isNameToken($fnTok) || TokenStream::isIdentifierLike($fnTok))) {
                    $sourceKind = 'function';
                    $rawTarget = $fnTok->text;
                    $sourceStart = $fnTok->pos;
                    $sourceEnd = $fnTok->pos + \strlen($rawTarget);
                    $stream->advance();
                }
            } else {
                $targetTok = $stream->current();
                if ($targetTok !== null && (TokenStream::isNameToken($targetTok) || TokenStream::isIdentifierLike($targetTok))) {
                    $sourceKind = 'class';
                    $rawTarget = $targetTok->text;
                    $sourceStart = $targetTok->pos;
                    $sourceEnd = $targetTok->pos + \strlen($rawTarget);
                    $stream->advance();

                    if ($stream->rawPeek()?->id === \T_DOUBLE_COLON) {
                        $stream->advance();
                        $mTok = $stream->current();
                        if ($mTok !== null && TokenStream::isIdentifierLike($mTok)) {
                            $sourceKind = 'method';
                            $memberName = $mTok->text;
                            $stream->advance();
                        }
                    }
                }
            }
        }

        while (! $stream->eof() && $stream->currentText() !== ';') {
            $stream->advance();
        }
        if ($stream->currentText() === ';') {
            $stream->advance();
        }

        if ($localNames !== []) {
            $ctx->reportImportTypeNames($localNames);
        }

        if ($entries !== []) {
            $ctx->reportImportTypeStatement($entries, $sourceKind, $rawTarget, $memberName, $sourceStart, $sourceEnd);
        }

        return true;
    }
}
