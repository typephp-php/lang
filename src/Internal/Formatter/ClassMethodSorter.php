<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\PatchSet;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeParser;

/**
 * Pure `\PhpToken` pre-pass stably sorting contiguous class/interface/trait/enum/anonymous-class
 * method declarations by configured visibility/lifecycle buckets while preserving attached
 * docblocks, `#[Attributes]`, trailing comments, section comment barriers, and non-method members.
 *
 * @phpstan-import-type MethodSortBucket from FormatOptions
 *
 * @phpstan-type MethodEntry array{
 *     rank: int,
 *     index: int,
 *     text: string,
 *     startOffset: int,
 *     endOffset: int
 * }
 *
 * @internal
 */
final class ClassMethodSorter
{
    private const DISALLOWED_CLASSLIKE_PREV_TOKENS = [
        \T_DOUBLE_COLON => true,
        \T_OBJECT_OPERATOR => true,
        \T_NULLSAFE_OBJECT_OPERATOR => true,
        \T_FUNCTION => true,
        \T_CONST => true,
    ];

    /**
     * @param list<MethodSortBucket> $order
     */
    public static function sort(string $source, array $order): string
    {
        if ($source === '' || $order === [] || stripos($source, 'function') === false) {
            return $source;
        }

        if (
            stripos($source, 'class') === false
            && stripos($source, 'interface') === false
            && stripos($source, 'trait') === false
            && stripos($source, 'enum') === false
        ) {
            return $source;
        }

        $stream = TokenStream::fromSource($source);
        $patches = new PatchSet();
        $nl = str_contains($source, "\r\n") ? "\r\n" : "\n";

        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stream->skipAttributeGroups();

                continue;
            }

            if (
                isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id])
                && ! TphpSyntax::startsHyphenatedType($stream)
            ) {
                $prev = TphpSyntax::previousSignificantToken($stream, $stream->index());
                $next = $stream->peekSignificant(1);
                if (
                    ($prev === null || ! isset(self::DISALLOWED_CLASSLIKE_PREV_TOKENS[$prev->id]))
                    && $next !== null
                    && $next->text !== ':'
                ) {
                    $stream->advance();
                    if (self::advanceToClassBodyOpenBrace($stream)) {
                        self::processClassBody($stream, $source, $nl, $order, $patches);

                        continue;
                    }
                }
            }

            $stream->advance();
        }

        return $patches->apply($source);
    }

    private static function advanceToClassBodyOpenBrace(TokenStream $stream): bool
    {
        while (! $stream->eof()) {
            $stream->skipTrivia();
            $tok = $stream->current();
            if ($tok === null) {
                return false;
            }
            if (TokenStream::isOpenBrace($tok)) {
                return true;
            }
            if ($tok->text === ';') {
                return false;
            }
            if ($tok->text === '(') {
                if (! $stream->skipBalanced('(', ')')) {
                    return false;
                }

                continue;
            }
            if ($tok->text === '<') {
                TphpSyntax::skipAngles($stream);

                continue;
            }
            $stream->advance();
        }

        return false;
    }

    /**
     * @param list<MethodSortBucket> $order
     */
    private static function processClassBody(
        TokenStream $stream,
        string $source,
        string $nl,
        array $order,
        PatchSet $patches,
    ): void {
        if ($stream->current() === null || ! TokenStream::isOpenBrace($stream->current())) {
            return;
        }

        $stream->advance();

        /** @var list<MethodEntry> $methodRun */
        $methodRun = [];

        while (! $stream->eof()) {
            $leading = self::scanLeadingTrivia($stream);

            if ($leading['brokeRun'] && $methodRun !== []) {
                self::flushMethodRun($methodRun, $source, $nl, $patches);
                $methodRun = [];
            }

            $tok = $stream->current();
            if ($tok === null) {
                break;
            }

            if (TokenStream::isCloseBrace($tok)) {
                if ($methodRun !== []) {
                    self::flushMethodRun($methodRun, $source, $nl, $patches);
                }
                $stream->advance();

                return;
            }

            $memberStartOffset = $leading['docToken'] !== null ? $leading['docToken']->pos : $tok->pos;
            $memberCp = $stream->checkpoint();

            while (! $stream->eof()) {
                $curr = $stream->current();
                if ($curr === null) {
                    break;
                }
                if ($curr->id === \T_ATTRIBUTE) {
                    $stream->skipAttributeGroups();

                    continue;
                }
                if ($curr->id === \T_DOC_COMMENT) {
                    $stream->advance();

                    continue;
                }
                if ($curr->id === \T_WHITESPACE) {
                    $stream->advance();

                    continue;
                }

                break;
            }

            $visibility = 'public';
            $isStatic = false;

            while (! $stream->eof()) {
                $mod = $stream->current();
                if ($mod === null || ! TphpSyntax::isModifierToken($mod) || TphpSyntax::startsHyphenatedType($stream)) {
                    break;
                }
                if ($mod->id === \T_PUBLIC) {
                    $visibility = 'public';
                } elseif ($mod->id === \T_PROTECTED) {
                    $visibility = 'protected';
                } elseif ($mod->id === \T_PRIVATE) {
                    $visibility = 'private';
                } elseif ($mod->id === \T_STATIC) {
                    $isStatic = true;
                }
                $stream->advance();
                $stream->skipTrivia();
                if (
                    $stream->currentText() === '('
                    && strtolower((string) $stream->peekSignificant(1)?->text) === 'set'
                    && $stream->peekSignificant(2)?->text === ')'
                ) {
                    $stream->skipBalanced('(', ')');
                    $stream->skipTrivia();
                }
            }

            $afterMods = $stream->current();

            if ($afterMods !== null && $afterMods->id === \T_FUNCTION) {
                $method = self::consumeMethodMember($stream, $source, $memberStartOffset, $visibility, $isStatic, $order, \count($methodRun));
                if ($method !== null) {
                    $methodRun[] = $method;

                    continue;
                }
            }

            if ($methodRun !== []) {
                self::flushMethodRun($methodRun, $source, $nl, $patches);
                $methodRun = [];
            }

            $stream->rollback($memberCp);
            $nonMethodEnd = self::skipNonMethodMember($stream);
            if ($nonMethodEnd !== null && $nonMethodEnd > $memberStartOffset) {
                $rawMember = substr($source, $memberStartOffset, $nonMethodEnd - $memberStartOffset);
                if (stripos($rawMember, 'class') !== false) {
                    $sortedNested = substr(self::sort('<?php ' . $rawMember, $order), 6);
                    if ($sortedNested !== $rawMember) {
                        $patches->add($memberStartOffset, $nonMethodEnd, $sortedNested);
                    }
                }
            }
        }

        if ($methodRun !== []) {
            self::flushMethodRun($methodRun, $source, $nl, $patches);
        }
    }

    /**
     * Scans trivia before a class member, capturing an attached docblock and flagging any
     * standalone regular comment or unattached docblock as a method-run barrier.
     *
     * @return array{docToken: ?PhpToken, brokeRun: bool}
     */
    private static function scanLeadingTrivia(TokenStream $stream): array
    {
        $brokeRun = false;
        /** @var PhpToken|null $docToken */
        $docToken = null;
        $blankAfterDoc = false;

        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null || ! TokenStream::isTrivia($tok)) {
                break;
            }

            if ($tok->id === \T_WHITESPACE) {
                if ($docToken !== null && substr_count($tok->text, "\n") >= 2) {
                    $blankAfterDoc = true;
                }
                $stream->advance();

                continue;
            }

            if ($tok->id === \T_DOC_COMMENT) {
                if ($docToken !== null) {
                    $brokeRun = true;
                }
                $docToken = $tok;
                $blankAfterDoc = false;
                $stream->advance();

                continue;
            }

            $brokeRun = true;
            $docToken = null;
            $blankAfterDoc = false;
            $stream->advance();
        }

        if ($blankAfterDoc) {
            $brokeRun = true;
            $docToken = null;
        }

        return [
            'docToken' => $docToken,
            'brokeRun' => $brokeRun,
        ];
    }

    /**
     * @param list<MethodSortBucket> $order
     *
     * @return MethodEntry|null
     */
    private static function consumeMethodMember(
        TokenStream $stream,
        string $source,
        int $memberStartOffset,
        string $visibility,
        bool $isStatic,
        array $order,
        int $index,
    ): ?array {
        $stream->advance();
        $stream->skipTrivia();

        if ($stream->currentText() === '&') {
            $stream->advance();
            $stream->skipTrivia();
        }

        $nameTok = $stream->current();
        if ($nameTok === null || ! TokenStream::isIdentifierLike($nameTok)) {
            return null;
        }
        $methodLower = strtolower($nameTok->text);
        $stream->advance();

        if (TphpSyntax::isGenericOpenToken($stream->rawPeek())) {
            TphpSyntax::skipAngles($stream);
        }

        $stream->skipTrivia();
        if ($stream->currentText() !== '(' || ! $stream->skipBalanced('(', ')')) {
            return null;
        }

        $stream->skipTrivia();
        if ($stream->currentText() === ':') {
            $stream->advance();
            $stream->skipTrivia();

            try {
                TypeParser::parse($stream, [], [], isProperty: false, isReturn: true, deferUnknownError: true);
            } catch (TranspileError) {
                return null;
            }
            $stream->skipTrivia();
        }

        $mutTok = $stream->current();
        if ($mutTok !== null && TokenStream::isIdentifierLike($mutTok) && strtolower($mutTok->text) === 'mutates') {
            $stream->advance();
            $stream->skipTrivia();
            if (TphpSyntax::isGenericOpenToken($stream->current())) {
                TphpSyntax::skipAngles($stream);
            } else {
                try {
                    TypeParser::parse($stream, [], [], isProperty: false, isReturn: true, deferUnknownError: true);
                } catch (TranspileError) {
                    return null;
                }
            }
            $stream->skipTrivia();
        }

        $bodyStart = $stream->current();
        if ($bodyStart === null) {
            return null;
        }

        if ($bodyStart->text === ';') {
            $bodyEnd = $bodyStart->pos + 1;
            $stream->advance();
        } elseif (TokenStream::isOpenBrace($bodyStart)) {
            if (! $stream->skipBalanced('{', '}')) {
                return null;
            }
            $bodyEnd = $stream->currentOffset();
        } else {
            return null;
        }

        $endOffset = self::consumeSameLineTrailingCommentEnd($stream, $bodyEnd);
        $rawText = substr($source, $memberStartOffset, $endOffset - $memberStartOffset);

        if (stripos($rawText, 'class') !== false) {
            $rawText = substr(self::sort('<?php ' . $rawText, $order), 6);
        }

        return [
            'rank' => self::resolveBucketRank($methodLower, $visibility, $isStatic, $order),
            'index' => $index,
            'text' => $rawText,
            'startOffset' => $memberStartOffset,
            'endOffset' => $endOffset,
        ];
    }

    private static function skipNonMethodMember(TokenStream $stream): ?int
    {
        $startIdx = $stream->index();
        $stream->skipAttributeGroups();
        $stream->skipTrivia();

        $first = $stream->current();
        if ($first === null || TokenStream::isCloseBrace($first)) {
            return null;
        }

        $isTraitUse = $first->id === \T_USE;
        $seenVar = false;
        $seenEquals = false;
        $expectBraceExpr = false;

        while (! $stream->eof()) {
            $tok = $stream->current();
            if ($tok === null) {
                return null;
            }

            if ($tok->text === ';') {
                $end = $tok->pos + 1;
                $stream->advance();

                return $end;
            }

            if ($tok->text === '(') {
                if (! $stream->skipBalanced('(', ')')) {
                    return null;
                }

                continue;
            }

            if ($tok->text === '[') {
                if (! $stream->skipBalanced('[', ']')) {
                    return null;
                }

                continue;
            }

            if ($tok->id === \T_VARIABLE && ! $seenEquals) {
                $seenVar = true;
                $stream->advance();

                continue;
            }

            if ($tok->text === '=' && ! $seenEquals) {
                $seenEquals = true;
                $stream->advance();

                continue;
            }

            if (
                $seenEquals
                && ($tok->id === \T_CLASS || $tok->id === \T_FUNCTION || $tok->id === \T_FN || $tok->id === \T_MATCH)
            ) {
                $expectBraceExpr = true;
                $stream->advance();

                continue;
            }

            if ($tok->id === \ord('{')) {
                if (! $stream->skipBalanced('{', '}')) {
                    return null;
                }

                if ($isTraitUse) {
                    return $stream->currentOffset();
                }

                if ($seenVar && ! $expectBraceExpr) {
                    return $stream->currentOffset();
                }

                $expectBraceExpr = false;

                continue;
            }

            if (TokenStream::isOpenBrace($tok)) {
                if (! $stream->skipBalanced('{', '}')) {
                    return null;
                }

                continue;
            }

            if (TokenStream::isCloseBrace($tok)) {
                if ($stream->index() === $startIdx) {
                    $stream->advance();
                }

                return null;
            }

            $stream->advance();
        }

        return null;
    }

    private static function consumeSameLineTrailingCommentEnd(TokenStream $stream, int $memberEnd): int
    {
        $cp = $stream->checkpoint();
        $tok = $stream->current();

        if ($tok !== null && $tok->id === \T_WHITESPACE) {
            if (str_contains($tok->text, "\n") || str_contains($tok->text, "\r")) {
                return $memberEnd;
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

        return $memberEnd;
    }

    /**
     * @param list<MethodSortBucket> $order
     */
    private static function resolveBucketRank(
        string $methodLower,
        string $visibility,
        bool $isStatic,
        array $order,
    ): int {
        /** @var array<string, int> $rankMap */
        $rankMap = [];
        foreach ($order as $idx => $bucket) {
            $rankMap[$bucket] = $idx;
        }

        if ($methodLower === '__construct' && isset($rankMap['construct'])) {
            return $rankMap['construct'];
        }

        if ($methodLower === '__destruct' && isset($rankMap['destruct'])) {
            return $rankMap['destruct'];
        }

        if (str_starts_with($methodLower, '__') && isset($rankMap['magic'])) {
            return $rankMap['magic'];
        }

        if ($isStatic) {
            $visStaticKey = $visibility . '_static';
            if (isset($rankMap[$visStaticKey])) {
                return $rankMap[$visStaticKey];
            }
            if (isset($rankMap['static'])) {
                return $rankMap['static'];
            }
        }

        if (isset($rankMap[$visibility])) {
            return $rankMap[$visibility];
        }

        return \count($order);
    }

    /**
     * @param list<MethodEntry> $run
     */
    private static function flushMethodRun(
        array $run,
        string $source,
        string $nl,
        PatchSet $patches,
    ): void {
        $startOffset = $run[0]['startOffset'];
        $endOffset = $run[\count($run) - 1]['endOffset'];

        $sorted = $run;
        usort(
            $sorted,
            static fn (array $a, array $b): int => ($a['rank'] <=> $b['rank']) ?: ($a['index'] <=> $b['index']),
        );

        $indent = self::extractLineIndent($source, $startOffset);
        $out = '';

        foreach ($sorted as $idx => $entry) {
            if ($idx > 0) {
                $out .= $nl . $nl . $indent;
            }
            $out .= $entry['text'];
        }

        $originalSlice = substr($source, $startOffset, $endOffset - $startOffset);
        if ($out !== $originalSlice) {
            $patches->add($startOffset, $endOffset, $out);
        }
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
