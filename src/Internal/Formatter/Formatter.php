<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

use PhpToken;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TypeParser;
use TypePHP\Lang\Lang;

/**
 * Token-based, 100% regex-free `.tphp` code formatter supporting PSR-12 / PER-CS 2.0
 * conventions plus `.tphp` generics, shapes, arrow callables, aliases, imports,
 * typestates, `out` params, pipes, typed locals, and PHP 8.4 property hooks.
 *
 * Fail-safe: returns input unchanged (and `[]` LSP edits) on syntax/transpile errors,
 * unbalanced delimiters, or mixed HTML templates.
 *
 * @phpstan-type FmtToken array{
 *     tok: PhpToken,
 *     text: string,
 *     newlinesBefore: int,
 *     spaceBefore: bool,
 *     isPipe: bool
 * }
 * @phpstan-type LspTextEdit array{
 *     range: array{
 *         start: array{line: int, character: int},
 *         end: array{line: int, character: int}
 *     },
 *     newText: string
 * }
 *
 * @internal
 */
final class Formatter
{
    private const CLASSLIKE_TOKENS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
    ];

    private const MODIFIER_TOKENS = [
        \T_PUBLIC => true,
        \T_PROTECTED => true,
        \T_PRIVATE => true,
        \T_STATIC => true,
        \T_FINAL => true,
        \T_ABSTRACT => true,
        \T_READONLY => true,
        \T_VAR => true,
    ];

    private const SPACE_BEFORE_PAREN_KEYWORDS = [
        \T_IF => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_FOR => true,
        \T_FOREACH => true,
        \T_SWITCH => true,
        \T_MATCH => true,
        \T_CATCH => true,
        \T_FN => true,
        \T_RETURN => true,
        \T_THROW => true,
        \T_ECHO => true,
        \T_PRINT => true,
        \T_YIELD => true,
        \T_YIELD_FROM => true,
        \T_NEW => true,
        \T_CLONE => true,
        \T_CASE => true,
        \T_USE => true,
        \T_AS => true,
        \T_AND_EQUAL => true,
        \T_LOGICAL_AND => true,
        \T_LOGICAL_OR => true,
        \T_LOGICAL_XOR => true,
    ];

    private const BINARY_OPERATOR_IDS = [
        \T_IS_EQUAL => true,
        \T_IS_IDENTICAL => true,
        \T_IS_NOT_EQUAL => true,
        \T_IS_NOT_IDENTICAL => true,
        \T_SPACESHIP => true,
        \T_IS_SMALLER_OR_EQUAL => true,
        \T_IS_GREATER_OR_EQUAL => true,
        \T_SL => true,
        \T_PLUS_EQUAL => true,
        \T_MINUS_EQUAL => true,
        \T_MUL_EQUAL => true,
        \T_DIV_EQUAL => true,
        \T_MOD_EQUAL => true,
        \T_CONCAT_EQUAL => true,
        \T_COALESCE_EQUAL => true,
        \T_AND_EQUAL => true,
        \T_OR_EQUAL => true,
        \T_XOR_EQUAL => true,
        \T_SL_EQUAL => true,
        \T_SR_EQUAL => true,
        \T_POW_EQUAL => true,
        \T_BOOLEAN_AND => true,
        \T_BOOLEAN_OR => true,
        \T_COALESCE => true,
        \T_DOUBLE_ARROW => true,
        \T_POW => true,
        \T_LOGICAL_AND => true,
        \T_LOGICAL_OR => true,
        \T_LOGICAL_XOR => true,
    ];

    private const CAST_TOKENS = [
        \T_INT_CAST => true,
        \T_STRING_CAST => true,
        \T_BOOL_CAST => true,
        \T_DOUBLE_CAST => true,
        \T_ARRAY_CAST => true,
        \T_OBJECT_CAST => true,
        \T_UNSET_CAST => true,
    ];

    private const DISALLOWED_LOCAL_TYPE_STARTERS = [
        \T_RETURN => true,
        \T_ECHO => true,
        \T_PRINT => true,
        \T_THROW => true,
        \T_YIELD => true,
        \T_YIELD_FROM => true,
        \T_STATIC => true,
        \T_CASE => true,
        \T_DEFAULT => true,
        \T_CLONE => true,
        \T_NEW => true,
        \T_GLOBAL => true,
        \T_INCLUDE => true,
        \T_INCLUDE_ONCE => true,
        \T_REQUIRE => true,
        \T_REQUIRE_ONCE => true,
        \T_EXIT => true,
        \T_BREAK => true,
        \T_CONTINUE => true,
        \T_GOTO => true,
        \T_IF => true,
        \T_ELSE => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_DO => true,
        \T_FOR => true,
        \T_FOREACH => true,
        \T_SWITCH => true,
        \T_MATCH => true,
        \T_TRY => true,
        \T_CATCH => true,
        \T_FINALLY => true,
        \T_NAMESPACE => true,
        \T_USE => true,
        \T_CONST => true,
        \T_FUNCTION => true,
        \T_FN => true,
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_ABSTRACT => true,
        \T_FINAL => true,
        \T_READONLY => true,
        \T_PUBLIC => true,
        \T_PROTECTED => true,
        \T_PRIVATE => true,
        \T_VAR => true,
        \T_DECLARE => true,
        \T_UNSET => true,
        \T_ISSET => true,
        \T_EMPTY => true,
        \T_EVAL => true,
        \T_ENDIF => true,
        \T_ENDFOR => true,
        \T_ENDFOREACH => true,
        \T_ENDWHILE => true,
        \T_ENDSWITCH => true,
        \T_ENDDECLARE => true,
        \T_INSTANCEOF => true,
        \T_EXTENDS => true,
        \T_IMPLEMENTS => true,
    ];

    private const HYPHENATED_KEYWORD_TYPE_STARTERS = [
        \T_CLASS => true,
        \T_INTERFACE => true,
        \T_TRAIT => true,
        \T_ENUM => true,
        \T_STATIC => true,
    ];

    private const SHAPE_BASE_WORDS = [
        'array' => true,
        'list' => true,
        'non-empty-array' => true,
        'non-empty-list' => true,
        'object' => true,
    ];

    private const CALLABLE_TYPE_WORDS = [
        'closure' => true,
        '\closure' => true,
        'callable' => true,
        'pure-callable' => true,
        'static-closure' => true,
        'static-pure-closure' => true,
    ];

    private const BLANK_LINE_BEFORE_STATEMENTS = [
        \T_RETURN => true,
        \T_THROW => true,
    ];

    private function __construct(
        private readonly string $indentUnit,
        private readonly string $source,
    ) {
    }

    /**
     * Formats `.tphp` source code. Returns `$source` unchanged on errors, unbalanced delimiters, or mixed HTML.
     */
    public static function format(
        string $source,
        string $filePath = '',
        int $tabSize = 4,
        bool $insertSpaces = true,
    ): string {
        if ($source === '') {
            return '';
        }

        /** @var list<PhpToken> $rawTokens */
        $rawTokens = PhpToken::tokenize($source);
        if (self::hasMixedHtml($rawTokens) || ! self::hasBalancedDelimiters($rawTokens)) {
            return $source;
        }

        $unit = $insertSpaces ? str_repeat(' ', max(1, min(16, $tabSize))) : "\t";
        $formatter = new self($unit, $source);
        $items = self::normalizeTokens($rawTokens);

        if ($items === []) {
            return $source;
        }

        $formatted = $formatter->emit($items);

        // Fail-safe: validate the formatted output (not raw unspaced input like `:int{` or `list < T >`)
        if (Lang::transpileWithMap($formatted, $filePath, tolerant: true)->hasErrors()) {
            return $source;
        }

        return $formatted;
    }

    /**
     * Returns minimal LSP `TextEdit`s for full-document formatting (`[]` if unchanged).
     *
     * @return list<LspTextEdit>
     */
    public static function formatToEdits(
        string $source,
        string $filePath = '',
        int $tabSize = 4,
        bool $insertSpaces = true,
    ): array {
        $formatted = self::format($source, $filePath, $tabSize, $insertSpaces);
        if ($formatted === $source) {
            return [];
        }

        return [self::buildMinimalLineDiffEdit($source, $formatted)];
    }

    /**
     * Returns minimal LSP `TextEdit`s for range formatting (`[$startLine..$endLine]`, 0-based inclusive).
     *
     * @return list<LspTextEdit>
     */
    public static function formatRangeToEdits(
        string $source,
        int $startLine,
        int $endLine,
        string $filePath = '',
        int $tabSize = 4,
        bool $insertSpaces = true,
    ): array {
        $formatted = self::format($source, $filePath, $tabSize, $insertSpaces);
        if ($formatted === $source) {
            return [];
        }

        $normOrig = str_replace("\r\n", "\n", $source);
        $origLines = explode("\n", $normOrig);
        $fmtLines = explode("\n", $formatted);

        $lineCount = \count($origLines);
        $from = max(0, min($startLine, $lineCount - 1));
        $to = max($from, min($endLine, $lineCount - 1));

        if (\count($fmtLines) === $lineCount) {
            $firstDiff = null;
            $lastDiff = null;
            for ($i = $from; $i <= $to; $i++) {
                if ($origLines[$i] !== $fmtLines[$i]) {
                    $firstDiff ??= $i;
                    $lastDiff = $i;
                }
            }

            if ($firstDiff === null || $lastDiff === null) {
                return [];
            }

            return [[
                'range' => [
                    'start' => ['line' => $firstDiff, 'character' => 0],
                    'end' => ['line' => $lastDiff, 'character' => self::utf16Length($origLines[$lastDiff])],
                ],
                'newText' => implode("\n", \array_slice($fmtLines, $firstDiff, $lastDiff - $firstDiff + 1)),
            ]];
        }

        return [self::buildMinimalLineDiffEdit($source, $formatted)];
    }

    /**
     * @param list<FmtToken> $items
     */
    private function emit(array $items): string
    {
        $count = \count($items);
        $out = '';
        $currentLineHasCode = false;

        /**
         * @var list<array{
         *     kind: 'block'|'classlike'|'hook'|'shape'|'import_brace'|'generic_decl'|'generic_args'|'callable_paren'|'type_paren'|'paren'|'bracket'|'attr'|'declare_paren',
         *     multiline: bool,
         *     indentAdded: bool,
         *     seenVarOrEq: bool,
         *     expectBound: bool,
         *     hasNonEmptyBody: bool
         * }> $stack
         */
        $stack = [];
        $indentLevel = 0;
        $continuationActive = false;
        $ternaryDepth = 0;

        $atStatementStart = true;
        $pendingClassLike = false;
        $pendingNamedCallable = false;
        $pendingClosureOrFn = false;
        $pendingPropertyHook = false;
        $pendingDeclare = false;
        $pendingImport = false;
        $pendingImportBrace = false;
        $pendingTypeAlias = false;
        $justClosedCallableParen = false;
        $justClosedTemplateDecl = false;
        $justSawCaseOrDefault = false;
        $inReturnType = false;
        $inAliasRhs = false;
        $inPropertyType = false;
        $inTypedLocal = false;
        $inMutates = false;
        $inExtendsOrImplements = false;
        $inHeaderBeforeBrace = false;
        $prevWasDeclBlockClose = false;
        $prevWasNamespaceStmt = false;
        $prevWasAliasStmt = false;
        $prevWasOpenTag = false;
        $prevWasCommentOrAttr = false;
        $prevClassMemberEnded = false;
        $prevClassMemberWasUseOrAlias = false;
        $currentStmtStartedWithUseOrAlias = false;
        $currentStmtIsDecl = false;
        $pendingNamespaceStmt = false;
        $lastAmpWasByRef = false;

        /** @var FmtToken|null $prev */
        $prev = null;
        /** @var FmtToken|null $prev2 */
        $prev2 = null;

        $streamForLookahead = TokenStream::fromSource($this->source);
        $hasPipeTokenConst = \defined('T_PIPE');
        $pipeTokenId = $hasPipeTokenConst ? (int) \constant('T_PIPE') : -1;

        for ($i = 0; $i < $count; $i++) {
            $item = $items[$i];
            $tok = $item['tok'];
            $text = $item['text'];
            $isPipe = $item['isPipe'] || ($hasPipeTokenConst && $tok->id === $pipeTokenId);
            $nextItem = ($i + 1 < $count) ? $items[$i + 1] : null;

            $topKind = $stack !== [] ? $stack[\count($stack) - 1]['kind'] : null;
            $inClasslike = $topKind === 'classlike';
            $inDeclare = $topKind === 'declare_paren';
            $inAttr = $topKind === 'attr';
            $inGeneric = $topKind === 'generic_decl' || $topKind === 'generic_args';
            $inTypeSlot = $this->isInTypeSlot(
                $stack,
                $inReturnType,
                $inAliasRhs,
                $inPropertyType,
                $inTypedLocal,
                $inMutates,
            );

            // Detect typed local declaration at statement start before emitting token
            if (
                $atStatementStart
                && ! $inClasslike
                && ! $inGeneric
                && $topKind !== 'shape'
                && $topKind !== 'import_brace'
                && $topKind !== 'attr'
                && ! $inTypeSlot
                && $this->isTypedLocalAt($items, $i, $count)
            ) {
                $inTypedLocal = true;
                $inTypeSlot = true;
            }

            // Detect generic `<` vs comparison `<`
            $isOpeningGeneric = false;
            $isTemplateDeclOpen = false;
            if ($text === '<' && ! $inAttr) {
                if (
                    $pendingClassLike
                    || $pendingNamedCallable
                    || $pendingClosureOrFn
                    || $pendingTypeAlias
                    || ($atStatementStart && self::isShorthandGenericArrowAt($items, $i, $count))
                    || ($prev !== null && ($prev['text'] === '=' || $prev['text'] === ',' || $prev['text'] === '(' || $prev['tok']->id === \T_RETURN || $prev['tok']->id === \T_DOUBLE_ARROW) && self::isShorthandGenericArrowAt($items, $i, $count))
                ) {
                    $isOpeningGeneric = true;
                    $isTemplateDeclOpen = true;
                } elseif (
                    $inTypeSlot
                    || $inMutates
                    || $inExtendsOrImplements
                    || ($prev2 !== null && ($prev2['tok']->id === \T_NEW || $prev2['tok']->id === \T_EXTENDS || $prev2['tok']->id === \T_IMPLEMENTS || $prev2['tok']->id === \T_USE))
                    || ($prev !== null && self::looksLikeGenericCallAngle($prev, $prev2, $items, $i, $count, $streamForLookahead))
                ) {
                    $isOpeningGeneric = true;
                }
            }

            $isClosingGeneric = ($text === '>' || $tok->id === \T_SR) && $inGeneric;
            $isShapeOpen = $text === '{' && $inTypeSlot && ! $inHeaderBeforeBrace && ! $pendingClassLike && ! $pendingPropertyHook && ! $pendingImport && $prev !== null && (TokenStream::isNameToken($prev['tok']) || TokenStream::isIdentifierLike($prev['tok']) || isset(self::SHAPE_BASE_WORDS[strtolower($prev['text'])]));
            $isAllmanBrace = $text === '{' && $inHeaderBeforeBrace && ! $isShapeOpen && ! $pendingImport && ! self::isEmptyBracesAhead($items, $i, $count);
            $isEmptyBracePair = $text === '{' && ! $isShapeOpen && ! $pendingImport && self::isEmptyBracesAhead($items, $i, $count);

            $isClosingBlockBrace = $text === '}' && ($topKind === 'block' || $topKind === 'classlike' || $topKind === 'hook' || $topKind === 'shape' || $topKind === 'import_brace');
            $isClosingMultiline = false;
            if (
                ($isClosingBlockBrace && $topKind !== 'shape' && $topKind !== 'import_brace')
                || ($text === ')' && $stack !== [] && $stack[\count($stack) - 1]['multiline'] && ($topKind === 'paren' || $topKind === 'callable_paren' || $topKind === 'type_paren'))
                || ($text === ']' && $stack !== [] && $stack[\count($stack) - 1]['multiline'] && $topKind === 'bracket')
                || ($isClosingGeneric && $stack !== [] && $stack[\count($stack) - 1]['multiline'])
                || ($text === '}' && $topKind === 'shape' && $stack !== [] && $stack[\count($stack) - 1]['multiline'])
            ) {
                $isClosingMultiline = true;
            }

            // Decide newline before current token
            $needNewline = false;
            $wantBlankLine = false;

            if ($prev !== null) {
                if ($isAllmanBrace) {
                    $needNewline = true;
                } elseif ($text === '}' && ($topKind === 'block' || $topKind === 'classlike' || $topKind === 'hook')) {
                    if ($prev['text'] === '{') {
                        $needNewline = false;
                    } else {
                        $needNewline = true;
                    }
                } elseif ($item['newlinesBefore'] > 0) {
                    $needNewline = true;
                    if ($item['newlinesBefore'] >= 2 && $prev['text'] !== '{') {
                        $wantBlankLine = true;
                    }
                } elseif ($isClosingMultiline && $item['newlinesBefore'] > 0) {
                    $needNewline = true;
                } elseif ($prev['text'] === '{' && ($topKind === 'block' || $topKind === 'classlike' || $topKind === 'hook') && $text !== '}') {
                    $needNewline = true;
                } elseif ($prev['text'] === ';' && $topKind !== 'paren' && $topKind !== 'declare_paren') {
                    $needNewline = true;
                } elseif ($prev['tok']->id === \T_OPEN_TAG) {
                    $needNewline = true;
                    $wantBlankLine = $text !== '}' && $tok->id !== \T_COMMENT && $tok->id !== \T_DOC_COMMENT;
                }

                // Mandatory blank lines between top-level sections / class members / before return|throw
                if ($prev['tok']->id === \T_OPEN_TAG && $tok->id !== \T_CLOSE_TAG) {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif ($prevWasNamespaceStmt && ! $prevWasCommentOrAttr) {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif ($topKind === null && $prevWasDeclBlockClose && ! $prevWasCommentOrAttr && $text !== '}') {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif ($topKind === null && $prevWasAliasStmt && ! $prevWasCommentOrAttr && ! self::startsImportOrTypeAlias($items, $i, $count) && $text !== '}') {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif ($topKind === null && $atStatementStart && ! $prevWasOpenTag && ! $prevWasCommentOrAttr && self::startsMajorDeclaration($items, $i, $count)) {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif ($inClasslike && $prevClassMemberEnded && ! $prevWasCommentOrAttr && $text !== '}') {
                    $nextIsUseOrAlias = self::startsImportOrTypeAlias($items, $i, $count) || $tok->id === \T_USE;
                    if (! ($prevClassMemberWasUseOrAlias && $nextIsUseOrAlias)) {
                        $needNewline = true;
                        $wantBlankLine = true;
                    }
                } elseif (
                    ! $inClasslike
                    && $atStatementStart
                    && isset(self::BLANK_LINE_BEFORE_STATEMENTS[$tok->id])
                    && $prev['text'] !== '{'
                    && $prev['text'] !== ':'
                    && ! $prevWasCommentOrAttr
                ) {
                    $needNewline = true;
                    $wantBlankLine = true;
                }
            }

            // Dedent before closing delimiter if starting a new line
            $popCount = 0;
            if ($isClosingMultiline && $needNewline && $stack !== []) {
                $topEntry = $stack[\count($stack) - 1];
                if ($topEntry['indentAdded']) {
                    $indentLevel = max(0, $indentLevel - 1);
                    $topEntry['indentAdded'] = false;
                    $stack[\count($stack) - 1] = $topEntry;
                }
            }

            if ($needNewline && $continuationActive && ($text === ';' || $text === '}' || $text === ')' || $text === ']')) {
                $continuationActive = false;
            }

            $isContinuationLine = $needNewline
                && $prev !== null
                && $prev['text'] !== ';'
                && $prev['text'] !== '{'
                && (
                    $tok->id === \T_OBJECT_OPERATOR
                    || $tok->id === \T_NULLSAFE_OBJECT_OPERATOR
                    || $isPipe
                );

            $currIsByRefAmp = $text === '&';

            if ($needNewline) {
                if ($isContinuationLine) {
                    $continuationActive = true;
                } elseif ($atStatementStart || $text === '}' || $prev['text'] === ';') {
                    $continuationActive = false;
                }

                $nlCount = $wantBlankLine ? 2 : 1;
                if ($prev !== null && $prev['tok']->id === \T_OPEN_TAG) {
                    $nlCount = 2;
                }
                $out .= str_repeat("\n", $nlCount);

                $effectiveIndent = $indentLevel + ($continuationActive && $isContinuationLine ? 1 : 0);
                $indentStr = str_repeat($this->indentUnit, max(0, $effectiveIndent));

                if ($tok->id === \T_DOC_COMMENT || ($tok->id === \T_COMMENT && str_starts_with($text, '/*'))) {
                    $out .= self::reindentBlockComment($text, $indentStr);
                } else {
                    $out .= $indentStr . $text;
                }
                $currentLineHasCode = true;
            } else {
                if ($prev !== null) {
                    $currIsByRefAmp = $text === '&' && (
                        $inTypeSlot
                        || $pendingNamedCallable
                        || $pendingClosureOrFn
                        || $prev['text'] === '('
                        || $prev['text'] === ','
                        || $prev['text'] === '['
                        || $prev['text'] === '='
                        || $prev['tok']->id === \T_DOUBLE_ARROW
                        || $prev['tok']->id === \T_AS
                        || $prev['tok']->id === \T_RETURN
                    );

                    $space = self::needsSpace(
                        $prev,
                        $item,
                        $nextItem,
                        $isPipe,
                        $inTypeSlot,
                        $inGeneric,
                        $isOpeningGeneric,
                        $isClosingGeneric,
                        $isShapeOpen,
                        $isEmptyBracePair,
                        $inDeclare,
                        $inAttr,
                        $inMutates,
                        $ternaryDepth,
                        $pendingNamedCallable,
                        $pendingClosureOrFn,
                        $pendingClassLike,
                        $pendingImport,
                        $pendingPropertyHook,
                        $topKind,
                        $lastAmpWasByRef,
                    );
                    if ($space) {
                        $out .= ' ';
                    }
                }
                $out .= $text;
                $currentLineHasCode = true;
            }

            // Track docblock/comment/attribute flags without resetting member/section flags
            if ($tok->id === \T_DOC_COMMENT || $tok->id === \T_COMMENT) {
                $prevWasCommentOrAttr = true;
                $prev = $item;

                continue;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stack[] = ['kind' => 'attr', 'multiline' => $nextItem !== null && $nextItem['newlinesBefore'] > 0, 'indentAdded' => false, 'seenVarOrEq' => false, 'expectBound' => false, 'hasNonEmptyBody' => false];
                $prevWasCommentOrAttr = true;
                $prev2 = $prev;
                $prev = $item;

                continue;
            }

            $prevWasOpenTag = $tok->id === \T_OPEN_TAG;
            $prevWasCommentOrAttr = false;
            $prevWasNamespaceStmt = false;
            $prevWasAliasStmt = false;
            $prevWasDeclBlockClose = false;
            $prevClassMemberEnded = false;
            $prevClassMemberWasUseOrAlias = false;

            // Update syntactic state after emitting `$text`
            if ($tok->id === \T_NAMESPACE) {
                $currentStmtIsDecl = false;
                $pendingNamespaceStmt = true;
                $atStatementStart = false;
            } elseif ($text === ';') {
                if ($pendingNamespaceStmt) {
                    $prevWasNamespaceStmt = true;
                    $pendingNamespaceStmt = false;
                } else {
                    $prevWasAliasStmt = $currentStmtStartedWithUseOrAlias;
                }
                if ($inClasslike) {
                    $prevClassMemberEnded = true;
                    $prevClassMemberWasUseOrAlias = $currentStmtStartedWithUseOrAlias;
                } else {
                    $prevClassMemberEnded = false;
                    $prevClassMemberWasUseOrAlias = false;
                }
                $prevWasDeclBlockClose = false;
                $currentStmtStartedWithUseOrAlias = false;
                $currentStmtIsDecl = false;
                $atStatementStart = true;
                $pendingClassLike = false;
                $pendingNamedCallable = false;
                $pendingClosureOrFn = false;
                $pendingPropertyHook = false;
                $pendingDeclare = false;
                $pendingImport = false;
                $pendingImportBrace = false;
                $pendingTypeAlias = false;
                $justClosedCallableParen = false;
                $justClosedTemplateDecl = false;
                $justSawCaseOrDefault = false;
                $inReturnType = false;
                $inAliasRhs = false;
                $inPropertyType = false;
                $inTypedLocal = false;
                $inMutates = false;
                $inExtendsOrImplements = false;
                $inHeaderBeforeBrace = false;
                $ternaryDepth = 0;
                $continuationActive = false;
            } elseif ($text === '{') {
                $kind = 'block';
                if ($pendingImport) {
                    $kind = 'import_brace';
                    $pendingImportBrace = true;
                } elseif ($isShapeOpen) {
                    $kind = 'shape';
                } elseif ($pendingPropertyHook) {
                    $kind = 'hook';
                } elseif ($pendingClassLike) {
                    $kind = 'classlike';
                }

                $isMultiline = $kind !== 'import_brace' && ! $isEmptyBracePair && ($nextItem !== null && ($nextItem['newlinesBefore'] > 0 || $kind === 'block' || $kind === 'classlike' || $kind === 'hook'));
                if ($isEmptyBracePair) {
                    $isMultiline = false;
                }
                $indentAdded = $isMultiline;
                if ($indentAdded) {
                    $indentLevel++;
                }

                $stack[] = [
                    'kind' => $kind,
                    'multiline' => $isMultiline,
                    'indentAdded' => $indentAdded,
                    'seenVarOrEq' => false,
                    'expectBound' => false,
                    'hasNonEmptyBody' => ! $isEmptyBracePair,
                ];

                if ($kind !== 'shape' && $kind !== 'import_brace') {
                    $pendingClassLike = false;
                    $pendingNamedCallable = false;
                    $pendingClosureOrFn = false;
                    $pendingPropertyHook = false;
                    $inReturnType = false;
                    $inAliasRhs = false;
                    $inPropertyType = false;
                    $inTypedLocal = false;
                    $inMutates = false;
                    $inExtendsOrImplements = false;
                    $inHeaderBeforeBrace = false;
                    $atStatementStart = true;
                    $prevClassMemberEnded = false;
                    $prevClassMemberWasUseOrAlias = false;
                    $prevWasNamespaceStmt = false;
                    $prevWasAliasStmt = false;
                    $prevWasDeclBlockClose = false;
                    $currentStmtStartedWithUseOrAlias = false;
                    $continuationActive = false;
                }
            } elseif ($text === '}') {
                $popped = $stack !== [] ? array_pop($stack) : null;
                if ($popped !== null && $popped['indentAdded']) {
                    $indentLevel = max(0, $indentLevel - 1);
                }

                $newTop = $stack !== [] ? $stack[\count($stack) - 1]['kind'] : null;
                if ($popped !== null && $popped['kind'] === 'import_brace') {
                    $pendingImportBrace = false;
                    $atStatementStart = false;
                } elseif ($popped !== null && $popped['kind'] === 'shape') {
                    $atStatementStart = false;
                } else {
                    $atStatementStart = true;
                    $prevWasNamespaceStmt = false;
                    $prevWasAliasStmt = false;
                    if ($newTop === 'classlike') {
                        $prevClassMemberEnded = true;
                        $prevClassMemberWasUseOrAlias = false;
                    } elseif ($newTop === null) {
                        $prevWasDeclBlockClose = true;
                    }
                    $continuationActive = false;
                }
            } elseif ($text === '(') {
                $kind = 'paren';
                if ($pendingDeclare) {
                    $kind = 'declare_paren';
                    $pendingDeclare = false;
                } elseif (
                    $pendingNamedCallable
                    || $pendingClosureOrFn
                    || $justClosedTemplateDecl
                    || ($prev !== null && isset(self::CALLABLE_TYPE_WORDS[strtolower($prev['text'])]) && $inTypeSlot)
                    || ($prev !== null && strtolower($prev['text']) === 'set' && ($inClasslike || $topKind === 'hook'))
                ) {
                    $kind = 'callable_paren';
                } elseif ($inTypeSlot) {
                    $kind = 'type_paren';
                }

                $isMultiline = $nextItem !== null && $nextItem['newlinesBefore'] > 0;
                $indentAdded = $isMultiline;
                if ($indentAdded) {
                    $indentLevel++;
                }

                $stack[] = [
                    'kind' => $kind,
                    'multiline' => $isMultiline,
                    'indentAdded' => $indentAdded,
                    'seenVarOrEq' => false,
                    'expectBound' => false,
                    'hasNonEmptyBody' => false,
                ];

                $pendingNamedCallable = false;
                $pendingClosureOrFn = false;
                $justClosedCallableParen = false;
                $justClosedTemplateDecl = false;
                $atStatementStart = false;
            } elseif ($text === ')') {
                $popped = $stack !== [] ? array_pop($stack) : null;
                if ($popped !== null) {
                    if ($popped['indentAdded']) {
                        $indentLevel = max(0, $indentLevel - 1);
                    }
                    if ($popped['kind'] === 'callable_paren' || $popped['kind'] === 'type_paren') {
                        $justClosedCallableParen = true;
                    }
                }
                $atStatementStart = false;
            } elseif ($text === '[') {
                $isMultiline = $nextItem !== null && $nextItem['newlinesBefore'] > 0;
                $indentAdded = $isMultiline;
                if ($indentAdded) {
                    $indentLevel++;
                }
                $stack[] = [
                    'kind' => 'bracket',
                    'multiline' => $isMultiline,
                    'indentAdded' => $indentAdded,
                    'seenVarOrEq' => false,
                    'expectBound' => false,
                    'hasNonEmptyBody' => false,
                ];
                $atStatementStart = false;
            } elseif ($text === ']') {
                $popped = $stack !== [] ? array_pop($stack) : null;
                if ($popped !== null && $popped['indentAdded']) {
                    $indentLevel = max(0, $indentLevel - 1);
                }
                $atStatementStart = false;
            } elseif ($isOpeningGeneric) {
                $isMultiline = $nextItem !== null && $nextItem['newlinesBefore'] > 0;
                $indentAdded = $isMultiline;
                if ($indentAdded) {
                    $indentLevel++;
                }
                $stack[] = [
                    'kind' => $isTemplateDeclOpen ? 'generic_decl' : 'generic_args',
                    'multiline' => $isMultiline,
                    'indentAdded' => $indentAdded,
                    'seenVarOrEq' => false,
                    'expectBound' => false,
                    'hasNonEmptyBody' => false,
                ];
                $atStatementStart = false;
            } elseif ($isClosingGeneric) {
                $pops = $tok->id === \T_SR ? 2 : 1;
                for ($p = 0; $p < $pops; $p++) {
                    if ($stack !== []) {
                        $tKind = $stack[\count($stack) - 1]['kind'];
                        if ($tKind === 'generic_decl' || $tKind === 'generic_args') {
                            $popped = array_pop($stack);
                            if ($popped['indentAdded']) {
                                $indentLevel = max(0, $indentLevel - 1);
                            }
                            if ($tKind === 'generic_decl' && $p === $pops - 1) {
                                $justClosedTemplateDecl = true;
                            }
                        }
                    }
                }
                $atStatementStart = false;
            } elseif ($tok->id === \T_DECLARE) {
                $pendingDeclare = true;
                $atStatementStart = false;
            } elseif (isset(self::CLASSLIKE_TOKENS[$tok->id]) && ($prev === null || $prev['tok']->id !== \T_DOUBLE_COLON)) {
                $pendingClassLike = true;
                $inHeaderBeforeBrace = true;
                $inPropertyType = false;
                $currentStmtIsDecl = true;
                $prevWasNamespaceStmt = false;
                $prevWasAliasStmt = false;
                $atStatementStart = false;
            } elseif ($tok->id === \T_FUNCTION) {
                $nextNonTrivia = $nextItem;
                $afterAmp = ($nextNonTrivia !== null && $nextNonTrivia['text'] === '&' && $i + 2 < $count) ? $items[$i + 2] : $nextNonTrivia;
                if ($afterAmp !== null && ($afterAmp['text'] === '(' || $afterAmp['text'] === '<')) {
                    $pendingClosureOrFn = true;
                } else {
                    $pendingNamedCallable = true;
                    $inHeaderBeforeBrace = true;
                }
                $inPropertyType = false;
                $currentStmtIsDecl = true;
                $prevWasNamespaceStmt = false;
                $prevWasAliasStmt = false;
                $atStatementStart = false;
            } elseif ($tok->id === \T_FN) {
                $pendingClosureOrFn = true;
                $inPropertyType = false;
                $atStatementStart = false;
            } elseif ($tok->id === \T_EXTENDS || $tok->id === \T_IMPLEMENTS) {
                $inExtendsOrImplements = true;
                $atStatementStart = false;
            } elseif ($tok->id === \T_CASE || $tok->id === \T_DEFAULT) {
                $justSawCaseOrDefault = true;
                $atStatementStart = false;
            } elseif ($tok->id === \T_VARIABLE) {
                if ($stack !== []) {
                    $topIdx = \count($stack) - 1;
                    if ($stack[$topIdx]['kind'] === 'callable_paren') {
                        $tFrame = $stack[$topIdx];
                        $tFrame['seenVarOrEq'] = true;
                        $stack[$topIdx] = $tFrame;
                    }
                }
                if ($inClasslike) {
                    $pendingPropertyHook = true;
                }
                $inPropertyType = false;
                $inTypedLocal = false;
                $atStatementStart = false;
            } elseif (self::isModifierToken($tok) && $inClasslike) {
                $inPropertyType = true;
                $prevWasNamespaceStmt = false;
                $atStatementStart = false;
            } elseif ($atStatementStart && $tok->id === \T_STRING && strtolower($tok->text) === 'import' && $nextItem !== null && strtolower($nextItem['text']) === 'type') {
                $pendingImport = true;
                $currentStmtStartedWithUseOrAlias = true;
                $prevWasNamespaceStmt = false;
                $atStatementStart = false;
            } elseif ($atStatementStart && $tok->id === \T_STRING && strtolower($tok->text) === 'type' && $nextItem !== null && TokenStream::isIdentifierLike($nextItem['tok'])) {
                $pendingTypeAlias = true;
                $currentStmtStartedWithUseOrAlias = true;
                $prevWasNamespaceStmt = false;
                $atStatementStart = false;
            } elseif ($atStatementStart && $tok->id === \T_USE && $inClasslike) {
                $currentStmtStartedWithUseOrAlias = true;
                $atStatementStart = false;
            } elseif ($tok->text === '?' && ! $inTypeSlot && ! $inPropertyType && ! $inReturnType && ! $inAliasRhs && $topKind !== 'shape' && ! $justClosedCallableParen) {
                $ternaryDepth++;
                $atStatementStart = false;
            } elseif ($tok->text === ':') {
                if ($justClosedCallableParen) {
                    $inReturnType = true;
                    $justClosedCallableParen = false;
                } elseif ($ternaryDepth > 0 && $topKind !== 'shape') {
                    $ternaryDepth--;
                } elseif ($justSawCaseOrDefault) {
                    $justSawCaseOrDefault = false;
                    $atStatementStart = true;
                }
                if (! $justSawCaseOrDefault && ! $inReturnType) {
                    $atStatementStart = false;
                }
            } elseif ($tok->text === '=') {
                if ($pendingTypeAlias) {
                    $pendingTypeAlias = false;
                    $inAliasRhs = true;
                } elseif ($stack !== []) {
                    $topIdx = \count($stack) - 1;
                    $tFrame = $stack[$topIdx];
                    if ($tFrame['kind'] === 'callable_paren') {
                        $tFrame['seenVarOrEq'] = true;
                    } elseif ($tFrame['kind'] === 'generic_decl') {
                        $tFrame['expectBound'] = true;
                    }
                    $stack[$topIdx] = $tFrame;
                }
                $inPropertyType = false;
                $inTypedLocal = false;
                $atStatementStart = false;
            } elseif ($tok->text === ',') {
                if ($stack !== []) {
                    $topIdx = \count($stack) - 1;
                    $tFrame = $stack[$topIdx];
                    if ($tFrame['kind'] === 'callable_paren') {
                        $tFrame['seenVarOrEq'] = false;
                    } elseif ($tFrame['kind'] === 'generic_decl') {
                        $tFrame['expectBound'] = false;
                    }
                    $stack[$topIdx] = $tFrame;
                }
                $atStatementStart = false;
            } elseif ($tok->id === \T_DOUBLE_ARROW) {
                $inReturnType = false;
                $inMutates = false;
                $atStatementStart = false;
            } elseif (strtolower($tok->text) === 'mutates' && ($prev === null || ($prev['tok']->id !== \T_OBJECT_OPERATOR && $prev['tok']->id !== \T_DOUBLE_COLON))) {
                $inMutates = true;
                $inReturnType = false;
                $atStatementStart = false;
            } elseif (strtolower($tok->text) === 'of' && $topKind === 'generic_decl' && $stack !== []) {
                $topIdx = \count($stack) - 1;
                $tFrame = $stack[$topIdx];
                $tFrame['expectBound'] = true;
                $stack[$topIdx] = $tFrame;
                $atStatementStart = false;
            } else {
                $atStatementStart = false;
            }

            if (
                $tok->text !== ')'
                && $tok->text !== '?'
                && ! TokenStream::isNameToken($tok)
                && ! TokenStream::isIdentifierLike($tok)
                && $tok->text !== '|'
                && $tok->text !== '&'
            ) {
                $justClosedCallableParen = false;
            }

            $lastAmpWasByRef = $currIsByRefAmp;

            $prev2 = $prev;
            $prev = $item;
        }

        unset($currentLineHasCode, $currentStmtIsDecl, $pendingImportBrace);

        return rtrim($out, " \t\n\r") . "\n";
    }

    /**
     * @param FmtToken $prev
     * @param FmtToken $curr
     * @param FmtToken|null $next
     */
    private static function needsSpace(
        array $prev,
        array $curr,
        ?array $next,
        bool $currIsPipe,
        bool $inTypeSlot,
        bool $inGeneric,
        bool $isOpeningGeneric,
        bool $isClosingGeneric,
        bool $isShapeOpen,
        bool $isEmptyBracePair,
        bool $inDeclare,
        bool $inAttr,
        bool $inMutates,
        int $ternaryDepth,
        bool $pendingNamedCallable,
        bool $pendingClosureOrFn,
        bool $pendingClassLike,
        bool $pendingImport,
        bool $pendingPropertyHook,
        ?string $topKind,
        bool $prevAmpWasByRef,
    ): bool {
        $pText = $prev['text'];
        $cText = $curr['text'];
        $pId = $prev['tok']->id;
        $cId = $curr['tok']->id;

        if ($pId === \T_OPEN_TAG) {
            return true;
        }

        if ($cId === \T_COMMENT || $cId === \T_DOC_COMMENT) {
            return true;
        }

        // Inside `declare(strict_types=1)`
        if ($inDeclare) {
            if ($pText === '=' || $cText === '=' || $pText === '(' || $cText === ')') {
                return false;
            }
        }

        // `public(set)` / `protected(set)` / `private(set)`
        if (
            $cText === '('
            && ($pId === \T_PUBLIC || $pId === \T_PROTECTED || $pId === \T_PRIVATE)
        ) {
            return false;
        }

        // Never space before `,`, `;`, `->`, `?->`, `::`, `)`, `]`
        if (
            $cText === ','
            || $cText === ';'
            || $cId === \T_OBJECT_OPERATOR
            || $cId === \T_NULLSAFE_OBJECT_OPERATOR
            || $cId === \T_DOUBLE_COLON
            || $cText === ')'
            || $cText === ']'
        ) {
            return false;
        }

        // Never space after `(`, `[`, `#[`, `->`, `?->`, `::`, `~`, `@`, `...`
        if (
            $pText === '('
            || $pText === '['
            || $pId === \T_ATTRIBUTE
            || $pId === \T_OBJECT_OPERATOR
            || $pId === \T_NULLSAFE_OBJECT_OPERATOR
            || $pId === \T_DOUBLE_COLON
            || $pText === '~'
            || $pText === '@'
            || $pId === \T_ELLIPSIS
        ) {
            return false;
        }

        // Unary `!` uses 1 space (`! $x`) to match repository `pint.json`
        if ($pText === '!') {
            return true;
        }

        // Pipe operator `|>`
        if ($currIsPipe || $prev['isPipe']) {
            return true;
        }

        // Shapes `array{...}`: no space before `{`, no space inside `{` / `}`
        if ($isShapeOpen) {
            return false;
        }
        if ($topKind === 'shape' && ($pText === '{' || $cText === '}')) {
            return false;
        }
        if ($topKind === 'import_brace' && ($pText === '{' || $cText === '}')) {
            return false;
        }

        // Empty braces `{}`
        if ($pText === '{' && $cText === '}') {
            return false;
        }

        // Generics `<` and `>` / `>>`
        if ($isOpeningGeneric) {
            return strtolower($pText) === 'mutates';
        }
        if ($pText === '<' && $inGeneric) {
            return false;
        }
        if ($isClosingGeneric) {
            return false;
        }
        if (($pText === '>' || $pId === \T_SR) && ($topKind !== 'block' && $topKind !== 'classlike' && $topKind !== 'hook')) {
            if ($cText === '(' || $cText === '[' || $cText === '>' || $cId === \T_SR || $cText === '|' || $cText === '&') {
                return false;
            }
        }

        // Opening brace `{`: always 1 space before it (for control/closure/hook/empty class/import)
        if ($cText === '{') {
            return ! $pendingImport || $pText === 'type';
        }

        // Opening paren `(`
        if ($cText === '(') {
            if ($pId === \T_FN || ($pendingClosureOrFn && $pId === \T_FUNCTION)) {
                return true;
            }
            if (isset(self::SPACE_BEFORE_PAREN_KEYWORDS[$pId])) {
                return true;
            }
            if ($pText === '=' || $pText === ',' || $pText === ':' || $pText === '?' || $pText === '&&' || $pText === '||' || $pText === '??' || $pId === \T_DOUBLE_ARROW || $pText === '=>' || $pText === '|' || $pText === '&' || $pText === '+' || $pText === '-' || $pText === '*' || $pText === '/' || $pText === '%' || $pText === '.' || isset(self::BINARY_OPERATOR_IDS[$pId])) {
                return true;
            }
            if (strtolower($pText) === 'mutates' || strtolower($pText) === 'of' || strtolower($pText) === 'as' || strtolower($pText) === 'from') {
                return true;
            }

            return false;
        }

        // Opening bracket `[`
        if ($cText === '[') {
            if (
                $pText === ')'
                || $pText === ']'
                || $pId === \T_VARIABLE
                || TokenStream::isNameToken($prev['tok'])
                || $pText === '>'
                || $pId === \T_SR
                || $pText === '}'
            ) {
                return false;
            }

            return true;
        }

        // Type-slot operators: no spaces around `|`, `&` (except by-ref `&$var`/`&...$var`), `-`, nullable `?`
        if ($inTypeSlot) {
            if ($cText === '|' || $pText === '|') {
                return false;
            }
            if ($pText === '&') {
                return false;
            }
            if ($cText === '&') {
                $isByRef = $next !== null && ($next['tok']->id === \T_VARIABLE || $next['tok']->id === \T_ELLIPSIS);

                return $isByRef;
            }
            if ($pText === '?' || ($cText === '?' && $topKind === 'shape')) {
                return false;
            }
            if ($cText === '-' || $pText === '-') {
                return false;
            }
        }

        // By-reference `&` (`&$x`, `function &foo`, `($a) & $b` stays binary)
        if ($pText === '&' && $prevAmpWasByRef && ($cId === \T_VARIABLE || $cId === \T_ELLIPSIS || $pendingNamedCallable || $pendingClosureOrFn)) {
            return false;
        }

        // Unary `-` (`-10`, `-$x`, `return -1`)
        if ($pText === '-' && ($cId === \T_LNUMBER || $cId === \T_DNUMBER || $cId === \T_VARIABLE)) {
            return false;
        }
        if ($cText === '-' && ($pText === '=' || $pText === ',' || $pText === ':' || $pText === '?' || $pId === \T_RETURN || $pId === \T_DOUBLE_ARROW || isset(self::BINARY_OPERATOR_IDS[$pId]))) {
            return true;
        }

        // Casts `(int) $a`, `(string) $x`
        if (isset(self::CAST_TOKENS[$pId])) {
            return true;
        }

        // Colon `:` — ternary gets spaces on both sides; return/shape/named-arg/case gets 0 before, 1 after
        if ($cText === ':') {
            return $ternaryDepth > 0 && $topKind !== 'shape' && ! $inMutates && ! $inTypeSlot;
        }
        if ($pText === ':') {
            return true;
        }

        // Question mark `?` — nullable vs ternary
        if ($pText === '?') {
            return $ternaryDepth > 0;
        }
        if ($cText === '?') {
            if ($topKind === 'shape') {
                return false;
            }

            return true;
        }

        // Binary operators & `=`
        if ($cText === '=' || $pText === '=' || isset(self::BINARY_OPERATOR_IDS[$cId]) || isset(self::BINARY_OPERATOR_IDS[$pId])) {
            return true;
        }
        if ($cText === '<' || $pText === '<' || $cText === '>' || $pText === '>' || $cId === \T_SR || $pId === \T_SR) {
            return true;
        }
        if ($cText === '.' || $pText === '.' || $cText === '+' || $pText === '+' || $cText === '-' || $pText === '-' || $cText === '*' || $pText === '*' || $cText === '/' || $pText === '/' || $cText === '%' || $pText === '%' || $cText === '|' || $pText === '|' || $cText === '&' || $pText === '&') {
            return true;
        }

        // Unused helper params kept explicit for readability
        unset($isEmptyBracePair, $inAttr, $pendingClassLike, $pendingPropertyHook);

        return true;
    }

    /**
     * @param list<array{
     *     kind: 'block'|'classlike'|'hook'|'shape'|'import_brace'|'generic_decl'|'generic_args'|'callable_paren'|'type_paren'|'paren'|'bracket'|'attr'|'declare_paren',
     *     multiline: bool,
     *     indentAdded: bool,
     *     seenVarOrEq: bool,
     *     expectBound: bool,
     *     hasNonEmptyBody: bool
     * }> $stack
     */
    private function isInTypeSlot(
        array $stack,
        bool $inReturnType,
        bool $inAliasRhs,
        bool $inPropertyType,
        bool $inTypedLocal,
        bool $inMutates,
    ): bool {
        if ($inReturnType || $inAliasRhs || $inPropertyType || $inTypedLocal || $inMutates) {
            return true;
        }

        if ($stack === []) {
            return false;
        }

        $top = $stack[\count($stack) - 1];
        if ($top['kind'] === 'generic_args' || $top['kind'] === 'shape' || $top['kind'] === 'type_paren') {
            return true;
        }
        if ($top['kind'] === 'generic_decl') {
            return $top['expectBound'];
        }
        if ($top['kind'] === 'callable_paren') {
            return ! $top['seenVarOrEq'];
        }

        return false;
    }

    /**
     * @param list<FmtToken> $items
     */
    private function isTypedLocalAt(array $items, int $idx, int $count): bool
    {
        $first = $items[$idx]['tok'];
        if ($first->id === \T_VARIABLE) {
            return false;
        }

        $isHyphenated = ($idx + 2 < $count)
            && $items[$idx + 1]['text'] === '-'
            && TokenStream::isIdentifierLike($items[$idx + 2]['tok']);

        if (
            isset(self::DISALLOWED_LOCAL_TYPE_STARTERS[$first->id])
            && ! (isset(self::HYPHENATED_KEYWORD_TYPE_STARTERS[$first->id]) && $isHyphenated)
        ) {
            return false;
        }

        if ($first->id === \T_STRING && ($idx + 1 < $count) && $items[$idx + 1]['text'] === '(' && strtolower($first->text) !== 'closure') {
            return false;
        }

        $sub = TokenStream::fromSource('<?php ' . substr($this->source, $first->pos));
        $sub->advance(); // `<?php`

        try {
            $parsed = TypeParser::parse($sub, [], [], false, false, true);
        } catch (TranspileError) {
            return false;
        }

        if ($parsed === null) {
            return false;
        }

        if (isset(self::CAST_TOKENS[$first->id]) && $parsed->endOffset === 6 + \strlen($first->text)) {
            return false;
        }

        $sub->skipTrivia();
        $varTok = $sub->current();
        if ($varTok === null || $varTok->id !== \T_VARIABLE || $varTok->text === '$this') {
            return false;
        }

        $sub->advance();
        $sub->skipTrivia();
        $afterVar = $sub->currentText();

        return $afterVar === '=' || $afterVar === ';' || $afterVar === ',';
    }

    /**
     * @param list<FmtToken> $items
     */
    private static function isShorthandGenericArrowAt(array $items, int $idx, int $count): bool
    {
        if ($items[$idx]['text'] !== '<') {
            return false;
        }

        $depth = 1;
        $i = $idx + 1;
        while ($i < $count && $depth > 0) {
            $t = $items[$i]['text'];
            $id = $items[$i]['tok']->id;
            if ($t === ';' || $t === '{' || $t === '}') {
                return false;
            }
            if ($t === '<') {
                $depth++;
            } elseif ($id === \T_SR) {
                $depth -= 2;
            } elseif ($t === '>') {
                $depth--;
            }
            $i++;
        }

        if ($depth !== 0 || $i >= $count || $items[$i]['text'] !== '(') {
            return false;
        }

        $paren = 1;
        $i++;
        while ($i < $count && $paren > 0) {
            if ($items[$i]['text'] === '(') {
                $paren++;
            } elseif ($items[$i]['text'] === ')') {
                $paren--;
            }
            $i++;
        }

        while ($i < $count && $items[$i]['tok']->id !== \T_DOUBLE_ARROW) {
            if ($items[$i]['text'] === ';' || $items[$i]['text'] === '{' || $items[$i]['text'] === '}') {
                return false;
            }
            $i++;
        }

        return $i < $count && $items[$i]['tok']->id === \T_DOUBLE_ARROW;
    }

    /**
     * @param FmtToken $prev
     * @param FmtToken|null $prev2
     * @param list<FmtToken> $items
     */
    private static function looksLikeGenericCallAngle(
        array $prev,
        ?array $prev2,
        array $items,
        int $idx,
        int $count,
        TokenStream $unusedStream,
    ): bool {
        unset($unusedStream);

        $isMemberTarget = $prev2 !== null && (
            $prev2['tok']->id === \T_OBJECT_OPERATOR
            || $prev2['tok']->id === \T_NULLSAFE_OBJECT_OPERATOR
            || $prev2['tok']->id === \T_DOUBLE_COLON
        );

        $isValidTarget = $isMemberTarget
            ? TokenStream::isIdentifierLike($prev['tok'])
            : (TokenStream::isNameToken($prev['tok']) || $prev['tok']->id === \T_VARIABLE);

        if (! $isValidTarget) {
            return false;
        }

        // Preserve spaced ALL-CAPS PHP constant comparisons (`FOO < BAR > ($x)`)
        if (! $isMemberTarget && $prev['tok']->id === \T_STRING && $items[$idx]['spaceBefore']) {
            $txt = $prev['text'];
            if (strtoupper($txt) === $txt && strtolower($txt) !== $txt) {
                return false;
            }
        }

        // Must be a balanced generic type list immediately followed by `(`
        $depth = 1;
        $i = $idx + 1;
        while ($i < $count && $depth > 0) {
            $tok = $items[$i]['tok'];
            $txt = $items[$i]['text'];
            if ($txt === ';' || $txt === '{' || $txt === '}' || $tok->id === \T_VARIABLE || $tok->id === \T_BOOLEAN_AND || $tok->id === \T_BOOLEAN_OR) {
                return false;
            }
            if ($txt === '<') {
                $depth++;
            } elseif ($tok->id === \T_SR) {
                $depth -= 2;
            } elseif ($txt === '>') {
                $depth--;
            }
            $i++;
        }

        return $depth === 0 && $i < $count && $items[$i]['text'] === '(';
    }

    /**
     * @param list<FmtToken> $items
     */
    private static function isEmptyBracesAhead(array $items, int $openIdx, int $count): bool
    {
        return $openIdx + 1 < $count && $items[$openIdx + 1]['text'] === '}';
    }

    /**
     * @param list<FmtToken> $items
     */
    private static function startsImportOrTypeAlias(array $items, int $idx, int $count): bool
    {
        if ($idx >= $count) {
            return false;
        }
        $lower = strtolower($items[$idx]['text']);
        if ($lower === 'import' && $idx + 1 < $count && strtolower($items[$idx + 1]['text']) === 'type') {
            return true;
        }

        return $lower === 'type' && $idx + 2 < $count && TokenStream::isIdentifierLike($items[$idx + 1]['tok']) && ($items[$idx + 2]['text'] === '=' || $items[$idx + 2]['text'] === '<');
    }

    /**
     * @param list<FmtToken> $items
     */
    private static function startsMajorDeclaration(array $items, int $idx, int $count): bool
    {
        $i = $idx;
        while ($i < $count && ($items[$i]['tok']->id === \T_DOC_COMMENT || $items[$i]['tok']->id === \T_COMMENT)) {
            $i++;
        }
        while ($i < $count && $items[$i]['tok']->id === \T_ATTRIBUTE) {
            $depth = 1;
            $i++;
            while ($i < $count && $depth > 0) {
                if ($items[$i]['text'] === '[' || $items[$i]['tok']->id === \T_ATTRIBUTE) {
                    $depth++;
                } elseif ($items[$i]['text'] === ']') {
                    $depth--;
                }
                $i++;
            }
        }
        while ($i < $count && self::isModifierToken($items[$i]['tok'])) {
            $i++;
        }
        if ($i >= $count) {
            return false;
        }

        $id = $items[$i]['tok']->id;

        return isset(self::CLASSLIKE_TOKENS[$id]) || $id === \T_FUNCTION;
    }

    private static function isModifierToken(PhpToken $tok): bool
    {
        if (isset(self::MODIFIER_TOKENS[$tok->id])) {
            return true;
        }

        return (\defined('T_PUBLIC_SET') && $tok->id === \constant('T_PUBLIC_SET'))
            || (\defined('T_PROTECTED_SET') && $tok->id === \constant('T_PROTECTED_SET'))
            || (\defined('T_PRIVATE_SET') && $tok->id === \constant('T_PRIVATE_SET'));
    }

    /**
     * @param list<PhpToken> $rawTokens
     */
    private static function hasMixedHtml(array $rawTokens): bool
    {
        foreach ($rawTokens as $tok) {
            if ($tok->id !== \T_INLINE_HTML) {
                continue;
            }
            $html = $tok->text;
            if ($tok->pos === 0 && str_starts_with($html, "\xEF\xBB\xBF")) {
                $html = substr($html, 3);
            }
            if ($html === '') {
                continue;
            }
            if ($tok->pos === 0 && str_starts_with($html, '#!')) {
                $trimmed = rtrim($html, "\r\n");
                if (! str_contains($trimmed, "\n") && ! str_contains($trimmed, "\r")) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * @param list<PhpToken> $rawTokens
     */
    private static function hasBalancedDelimiters(array $rawTokens): bool
    {
        $paren = 0;
        $bracket = 0;
        $brace = 0;

        foreach ($rawTokens as $tok) {
            if (TokenStream::isTrivia($tok)) {
                continue;
            }
            if ($tok->text === '(') {
                $paren++;
            } elseif ($tok->text === ')') {
                $paren--;
                if ($paren < 0) {
                    return false;
                }
            } elseif ($tok->text === '[' || $tok->id === \T_ATTRIBUTE) {
                $bracket++;
            } elseif ($tok->text === ']') {
                $bracket--;
                if ($bracket < 0) {
                    return false;
                }
            } elseif (TokenStream::isOpenBrace($tok)) {
                $brace++;
            } elseif (TokenStream::isCloseBrace($tok)) {
                $brace--;
                if ($brace < 0) {
                    return false;
                }
            }
        }

        return $paren === 0 && $bracket === 0 && $brace === 0;
    }

    /**
     * @param list<PhpToken> $rawTokens
     *
     * @return list<FmtToken>
     */
    private static function normalizeTokens(array $rawTokens): array
    {
        /** @var list<FmtToken> $items */
        $items = [];
        $count = \count($rawTokens);
        $pendingNewlines = 0;
        $pendingSpace = false;

        for ($i = 0; $i < $count; $i++) {
            $tok = $rawTokens[$i];

            if ($tok->id === \T_WHITESPACE) {
                $nl = substr_count($tok->text, "\n");
                if ($nl > 0) {
                    $pendingNewlines += $nl;
                } else {
                    $pendingSpace = true;
                }

                continue;
            }

            if ($tok->id === \T_INLINE_HTML) {
                $items[] = [
                    'tok' => $tok,
                    'text' => $tok->text,
                    'newlinesBefore' => 0,
                    'spaceBefore' => false,
                    'isPipe' => false,
                ];
                $pendingNewlines = 0;
                $pendingSpace = false;

                continue;
            }

            // Combine PHP 8.2–8.4 `|` + `>` into a single pipe token
            if (
                $tok->text === '|'
                && $i + 1 < $count
                && $rawTokens[$i + 1]->text === '>'
            ) {
                $items[] = [
                    'tok' => $tok,
                    'text' => '|>',
                    'newlinesBefore' => $pendingNewlines,
                    'spaceBefore' => $pendingSpace,
                    'isPipe' => true,
                ];
                $i++;
                $pendingNewlines = 0;
                $pendingSpace = false;

                continue;
            }

            $text = $tok->text;
            $trailingNewlines = 0;

            if ($tok->id === \T_OPEN_TAG) {
                $trailingNewlines = substr_count($text, "\n");
                $text = rtrim($text, " \t\r\n");
            } elseif ($tok->id === \T_COMMENT && ! str_starts_with($text, '/*')) {
                $trailingNewlines = substr_count($text, "\n");
                $text = rtrim($text, "\r\n");
            } elseif (isset(self::CAST_TOKENS[$tok->id])) {
                $text = '(' . trim(substr($text, 1, -1)) . ')';
            }

            $items[] = [
                'tok' => $tok,
                'text' => $text,
                'newlinesBefore' => $pendingNewlines,
                'spaceBefore' => $pendingSpace,
                'isPipe' => false,
            ];

            $pendingNewlines = $trailingNewlines;
            $pendingSpace = false;
        }

        return $items;
    }

    private static function reindentBlockComment(string $comment, string $indentStr): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $comment));
        $out = [];
        foreach ($lines as $idx => $line) {
            if ($idx === 0) {
                $out[] = $indentStr . ltrim($line, " \t");
            } else {
                $trimmed = ltrim($line, " \t");
                $out[] = str_starts_with($trimmed, '*')
                    ? ($indentStr . ' ' . $trimmed)
                    : ($indentStr . $trimmed);
            }
        }

        return implode("\n", $out);
    }

    /**
     * @return LspTextEdit
     */
    private static function buildMinimalLineDiffEdit(string $original, string $formatted): array
    {
        $origLines = explode("\n", str_replace("\r\n", "\n", $original));
        $fmtLines = explode("\n", $formatted);

        $origCount = \count($origLines);
        $fmtCount = \count($fmtLines);

        $prefix = 0;
        while ($prefix < $origCount && $prefix < $fmtCount && $origLines[$prefix] === $fmtLines[$prefix]) {
            $prefix++;
        }

        $origEnd = $origCount - 1;
        $fmtEnd = $fmtCount - 1;
        while ($origEnd >= $prefix && $fmtEnd >= $prefix && $origLines[$origEnd] === $fmtLines[$fmtEnd]) {
            $origEnd--;
            $fmtEnd--;
        }

        if ($origEnd < $prefix) {
            // Pure insertion at line `$prefix`
            $insertLine = min($prefix, $origCount - 1);
            $newText = implode("\n", \array_slice($fmtLines, $prefix, $fmtEnd - $prefix + 1));

            return [
                'range' => [
                    'start' => ['line' => $insertLine, 'character' => 0],
                    'end' => ['line' => $insertLine, 'character' => 0],
                ],
                'newText' => $newText . "\n",
            ];
        }

        $newLines = $fmtEnd >= $prefix
            ? \array_slice($fmtLines, $prefix, $fmtEnd - $prefix + 1)
            : [];

        return [
            'range' => [
                'start' => ['line' => $prefix, 'character' => 0],
                'end' => ['line' => $origEnd, 'character' => self::utf16Length($origLines[$origEnd])],
            ],
            'newText' => implode("\n", $newLines),
        ];
    }

    private static function utf16Length(string $text): int
    {
        $len = \strlen($text);
        $pos = 0;
        $units = 0;

        while ($pos < $len) {
            $byte = \ord($text[$pos]);
            if ($byte < 0x80) {
                $pos += 1;
                $units += 1;
            } elseif (($byte & 0xE0) === 0xC0) {
                $pos += 2;
                $units += 1;
            } elseif (($byte & 0xF0) === 0xE0) {
                $pos += 3;
                $units += 1;
            } elseif (($byte & 0xF8) === 0xF0) {
                $pos += 4;
                $units += 2;
            } else {
                $pos += 1;
                $units += 1;
            }
        }

        return $units;
    }
}
