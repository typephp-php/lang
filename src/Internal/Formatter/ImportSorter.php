<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

use TypePHP\Lang\Internal\Transpiler\HierarchySymbolScanner;
use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\TokenStream;

/**
 * Pure `\PhpToken` pre-pass sorting namespace-level `use` import blocks in PER-CS 3 order
 * (class -> function -> const) alphabetically or by length, while respecting comment dividers,
 * braced namespaces, and group `use` imports.
 *
 * @phpstan-type ImportStmt array{
 *     groupRank: 0|1|2,
 *     sortKey: string,
 *     text: string,
 *     startOffset: int,
 *     endOffset: int
 * }
 *
 * @internal
 */
final class ImportSorter
{
    /**
     * @param 'alpha'|'length' $mode
     */
    public static function sort(string $source, string $mode = 'alpha'): string
    {
        if ($source === '' || stripos($source, 'use') === false) {
            return $source;
        }

        $stream = TokenStream::fromSource($source);
        $patches = new PatchSet();
        $nl = str_contains($source, "\r\n") ? "\r\n" : "\n";

        /** @var list<'namespace'|'other'> $braceStack */
        $braceStack = [];
        /** @var list<ImportStmt> $run */
        $run = [];
        $atStmtStart = true;

        while (! $stream->eof()) {
            $sawComment = self::skipTriviaDetectingComments($stream);
            if ($sawComment && $run !== []) {
                self::flushRun($run, $source, $nl, $mode, $patches);
                $run = [];
            }

            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            $atNamespaceScope = $braceStack === [] || $braceStack === ['namespace'];

            if ($atNamespaceScope && $tok->id === \T_NAMESPACE) {
                $parsedNs = HierarchySymbolScanner::tryConsumeNamespaceDeclaration($stream);
                if ($parsedNs !== null) {
                    if ($run !== []) {
                        self::flushRun($run, $source, $nl, $mode, $patches);
                        $run = [];
                    }

                    $stream->skipTrivia();
                    $afterNs = $stream->current();
                    if ($afterNs !== null && TokenStream::isOpenBrace($afterNs)) {
                        $braceStack[] = 'namespace';
                        $stream->advance();
                    }
                    $atStmtStart = true;

                    continue;
                }
            }

            if (
                $atNamespaceScope
                && $atStmtStart
                && $tok->id === \T_USE
                && $stream->peekSignificant(1)?->text !== '('
            ) {
                $stmt = self::parseImportStatement($stream, $source, $mode);
                if ($stmt !== null) {
                    $run[] = $stmt;
                    $atStmtStart = true;

                    continue;
                }

                if ($run !== []) {
                    self::flushRun($run, $source, $nl, $mode, $patches);
                    $run = [];
                }
                $atStmtStart = true;

                continue;
            }

            if ($run !== []) {
                self::flushRun($run, $source, $nl, $mode, $patches);
                $run = [];
            }

            if (TokenStream::isOpenBrace($tok)) {
                $braceStack[] = 'other';
                $stream->advance();
                $atStmtStart = true;

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                if ($braceStack !== []) {
                    array_pop($braceStack);
                }
                $stream->advance();
                $atStmtStart = true;

                continue;
            }

            if ($tok->text === ';' || $tok->id === \T_OPEN_TAG || $tok->id === \T_CLOSE_TAG) {
                $stream->advance();
                $atStmtStart = true;

                continue;
            }

            $stream->advance();
            $atStmtStart = false;
        }

        if ($run !== []) {
            self::flushRun($run, $source, $nl, $mode, $patches);
        }

        return $patches->apply($source);
    }

    /**
     * Advances past whitespace and comments, returning true if any comment token was crossed.
     */
    private static function skipTriviaDetectingComments(TokenStream $stream): bool
    {
        $sawComment = false;

        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null || ! TokenStream::isTrivia($tok)) {
                break;
            }
            if ($tok->id === \T_COMMENT || $tok->id === \T_DOC_COMMENT) {
                $sawComment = true;
            }
            $stream->advance();
        }

        return $sawComment;
    }

    /**
     * @param 'alpha'|'length' $mode
     *
     * @return ImportStmt|null
     */
    private static function parseImportStatement(TokenStream $stream, string $source, string $mode): ?array
    {
        $startTok = $stream->current();
        if ($startTok === null || $startTok->id !== \T_USE) {
            return null;
        }

        $startOffset = $startTok->pos;
        $stream->advance();
        $stream->skipTrivia();

        /** @var 0|1|2 $groupRank */
        $groupRank = 0;
        $afterUse = $stream->current();
        if ($afterUse !== null && $afterUse->id === \T_FUNCTION) {
            $groupRank = 1;
            $stream->advance();
            $stream->skipTrivia();
        } elseif ($afterUse !== null && $afterUse->id === \T_CONST) {
            $groupRank = 2;
            $stream->advance();
            $stream->skipTrivia();
        }

        $sortKey = '';
        $groupOpenPos = null;
        $groupClosePos = null;
        $hasInnerComments = false;
        $braceDepth = 0;

        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null) {
                return null;
            }

            if ($tok->id === \T_COMMENT || $tok->id === \T_DOC_COMMENT) {
                $hasInnerComments = true;
                $stream->advance();

                continue;
            }

            if ($tok->id === \T_WHITESPACE) {
                $stream->advance();

                continue;
            }

            if ($tok->text === ';' && $braceDepth === 0) {
                $semiEnd = $tok->pos + 1;
                $stream->advance();

                $endOffset = self::consumeSameLineTrailingCommentEnd($stream, $semiEnd);
                $rawText = substr($source, $startOffset, $endOffset - $startOffset);

                if (
                    $groupOpenPos !== null
                    && $groupClosePos !== null
                    && ! $hasInnerComments
                    && ! str_contains(substr($source, $groupOpenPos, $groupClosePos - $groupOpenPos + 1), "\n")
                ) {
                    $rawText = self::sortSingleLineGroupUse($rawText, $groupOpenPos - $startOffset, $groupClosePos - $startOffset, $mode);
                }

                $cleanKey = ltrim($sortKey, '\\');
                if ($cleanKey === '') {
                    return null;
                }

                return [
                    'groupRank' => $groupRank,
                    'sortKey' => $cleanKey,
                    'text' => $rawText,
                    'startOffset' => $startOffset,
                    'endOffset' => $endOffset,
                ];
            }

            if ($tok->text === '{') {
                if ($braceDepth === 0) {
                    $groupOpenPos = $tok->pos;
                }
                $braceDepth++;
                $stream->advance();

                continue;
            }

            if ($tok->text === '}') {
                if ($braceDepth > 0) {
                    $braceDepth--;
                    if ($braceDepth === 0) {
                        $groupClosePos = $tok->pos;
                    }
                }
                $stream->advance();

                continue;
            }

            if ($braceDepth === 0 && $sortKey === '' && (TokenStream::isNameToken($tok) || $tok->id === \T_NS_SEPARATOR)) {
                $name = '';
                while (
                    ($curr = $stream->current()) !== null
                    && (TokenStream::isNameToken($curr) || $curr->id === \T_NS_SEPARATOR)
                ) {
                    $name .= $curr->text;
                    $stream->advance();
                }
                $sortKey = rtrim($name, '\\');

                continue;
            }

            $stream->advance();
        }

        return null;
    }

    /**
     * Includes a trailing same-line `//` or single-line `/* ... *\/` comment attached to a `use` statement.
     */
    private static function consumeSameLineTrailingCommentEnd(TokenStream $stream, int $semiEnd): int
    {
        $cp = $stream->checkpoint();
        $tok = $stream->current();

        if ($tok !== null && $tok->id === \T_WHITESPACE) {
            if (str_contains($tok->text, "\n") || str_contains($tok->text, "\r")) {
                return $semiEnd;
            }
            $stream->advance();
            $tok = $stream->current();
        }

        if ($tok !== null && $tok->id === \T_COMMENT) {
            $trimmed = rtrim($tok->text, "\r\n");
            if (! str_contains($trimmed, "\n") && ! str_contains($trimmed, "\r")) {
                $stream->advance();

                return $tok->pos + \strlen($trimmed);
            }
        }

        $stream->rollback($cp);

        return $semiEnd;
    }

    /**
     * @param 'alpha'|'length' $mode
     */
    private static function sortSingleLineGroupUse(string $rawText, int $relOpen, int $relClose, string $mode): string
    {
        $inner = substr($rawText, $relOpen + 1, $relClose - $relOpen - 1);
        $rawParts = explode(',', $inner);
        /** @var list<array{rank: 0|1|2, key: string, text: string}> $entries */
        $entries = [];

        foreach ($rawParts as $part) {
            $trimmed = trim($part);
            if ($trimmed === '') {
                continue;
            }

            /** @var 0|1|2 $rank */
            $rank = 0;
            $keyPart = $trimmed;
            $lower = strtolower($trimmed);
            if (str_starts_with($lower, 'function ')) {
                $rank = 1;
                $keyPart = ltrim(substr($trimmed, 9));
            } elseif (str_starts_with($lower, 'const ')) {
                $rank = 2;
                $keyPart = ltrim(substr($trimmed, 6));
            }

            $entries[] = [
                'rank' => $rank,
                'key' => ltrim($keyPart, '\\'),
                'text' => $trimmed,
            ];
        }

        if (\count($entries) <= 1) {
            return $rawText;
        }

        usort($entries, static function (array $a, array $b) use ($mode): int {
            if ($a['rank'] !== $b['rank']) {
                return $a['rank'] <=> $b['rank'];
            }

            return self::compareKeys($a['key'], $b['key'], $mode);
        });

        $sortedInner = implode(', ', array_column($entries, 'text'));

        return substr($rawText, 0, $relOpen + 1) . $sortedInner . substr($rawText, $relClose);
    }

    /**
     * @param list<ImportStmt> $run
     * @param 'alpha'|'length' $mode
     */
    private static function flushRun(
        array $run,
        string $source,
        string $nl,
        string $mode,
        PatchSet $patches,
    ): void {
        $startOffset = $run[0]['startOffset'];
        $endOffset = $run[\count($run) - 1]['endOffset'];

        $sorted = $run;
        usort($sorted, static function (array $a, array $b) use ($mode): int {
            if ($a['groupRank'] !== $b['groupRank']) {
                return $a['groupRank'] <=> $b['groupRank'];
            }

            return self::compareKeys($a['sortKey'], $b['sortKey'], $mode);
        });

        $indent = self::extractLineIndent($source, $startOffset);
        $out = '';
        $prevRank = null;

        foreach ($sorted as $idx => $entry) {
            if ($idx > 0) {
                $out .= ($prevRank !== $entry['groupRank'] ? ($nl . $nl) : $nl) . $indent;
            }
            $out .= $entry['text'];
            $prevRank = $entry['groupRank'];
        }

        $originalSlice = substr($source, $startOffset, $endOffset - $startOffset);
        if ($out !== $originalSlice) {
            $patches->add($startOffset, $endOffset, $out);
        }
    }

    /**
     * @param 'alpha'|'length' $mode
     */
    private static function compareKeys(string $a, string $b, string $mode): int
    {
        if ($mode === 'length') {
            $lenCmp = \strlen($a) <=> \strlen($b);
            if ($lenCmp !== 0) {
                return $lenCmp;
            }
        }

        return strcasecmp($a, $b) ?: strcmp($a, $b);
    }

    private static function extractLineIndent(string $source, int $offset): string
    {
        if ($offset <= 0) {
            return '';
        }

        $lineStart = $offset;
        while ($lineStart > 0 && $source[$lineStart - 1] !== "\n") {
            $lineStart--;
        }

        $indentEnd = $lineStart;
        while ($indentEnd < $offset && ($source[$indentEnd] === ' ' || $source[$indentEnd] === "\t")) {
            $indentEnd++;
        }

        return $indentEnd > $lineStart ? substr($source, $lineStart, $indentEnd - $lineStart) : '';
    }
}
