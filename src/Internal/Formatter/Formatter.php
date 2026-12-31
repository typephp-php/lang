<?php

declare(strict_types=1);

namespace TypePHP\Lang\Internal\Formatter;

use PhpParser\Error as PhpParserError;
use PhpToken;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Lang\Exception\TranspileError;
use TypePHP\Lang\Internal\Features\PrimaryConstructor\PrimaryConstructorFormatter;
use TypePHP\Lang\Internal\Language\FeatureRegistry;
use TypePHP\Lang\Internal\Language\FormatterDirective;
use TypePHP\Lang\Internal\Transpiler\TokenStream;
use TypePHP\Lang\Internal\Transpiler\TphpSyntax;
use TypePHP\Lang\Internal\Transpiler\TypeParser;
use TypePHP\Lang\Internal\Util\Utf16;
use TypePHP\Lang\Lang;

/**
 * Token-based, 100% regex-free `.tphp` code formatter supporting PER Coding Style 3.1
 * conventions plus `.tphp` generics, shapes, arrow callables, aliases, imports,
 * typestates, `out` params, pipes, typed locals, and PHP 8.4 property hooks.
 *
 * Fail-safe: returns input unchanged (and `[]` LSP edits) on syntax/transpile errors,
 * unbalanced delimiters, or mixed HTML templates.
 *
 * @phpstan-type FmtToken array{
 *     tok: PhpToken,
 *     rawIdx: int,
 *     text: string,
 *     newlinesBefore: int,
 *     spaceBefore: bool,
 *     isPipe: bool
 * }
 * @phpstan-type FmtStackFrame array{
 *     kind: 'block'|'classlike'|'hook'|'shape'|'import_brace'|'generic_decl'|'generic_args'|'callable_paren'|'use_paren'|'type_paren'|'paren'|'bracket'|'attr'|'declare_paren',
 *     multiline: bool,
 *     indentAdded: bool,
 *     prevIndentLevel: int,
 *     prevContinuation: bool,
 *     prevOperatorContIndent: ?int,
 *     prevPendingClassLike: bool,
 *     prevPendingDeclBlock: bool,
 *     prevInHeaderBeforeBrace: bool,
 *     prevForceSameLineBrace: bool,
 *     prevInExtendsOrImplements: bool,
 *     closingIndent: int,
 *     seenVarOrEq: bool,
 *     expectBound: bool,
 *     condState: 'none'|'after_is'|'after_q',
 *     isDecl: bool,
 *     isDo: bool,
 *     ternaryDepth: int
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
final readonly class Formatter
{
    private const array SPACE_BEFORE_PAREN_KEYWORDS = [
        \T_IF => true,
        \T_ELSEIF => true,
        \T_WHILE => true,
        \T_FOR => true,
        \T_FOREACH => true,
        \T_SWITCH => true,
        \T_MATCH => true,
        \T_CATCH => true,
        \T_RETURN => true,
        \T_THROW => true,
        \T_ECHO => true,
        \T_PRINT => true,
        \T_YIELD => true,
        \T_YIELD_FROM => true,
        \T_NEW => true,
        \T_CASE => true,
        \T_USE => true,
        \T_AS => true,
        \T_AND_EQUAL => true,
        \T_LOGICAL_AND => true,
        \T_LOGICAL_OR => true,
        \T_LOGICAL_XOR => true,
    ];

    private const array BINARY_OPERATOR_IDS = [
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

    private const array BLANK_LINE_BEFORE_STATEMENTS = [
        \T_RETURN => true,
        \T_THROW => true,
    ];

    private const array VALUE_ENDING_TOKENS = [
        \T_VARIABLE => true,
        \T_LNUMBER => true,
        \T_DNUMBER => true,
        \T_STRING => true,
        \T_NAME_QUALIFIED => true,
        \T_NAME_FULLY_QUALIFIED => true,
        \T_NAME_RELATIVE => true,
        \T_CONSTANT_ENCAPSED_STRING => true,
        \T_LINE => true,
        \T_FILE => true,
        \T_DIR => true,
        \T_CLASS_C => true,
        \T_TRAIT_C => true,
        \T_METHOD_C => true,
        \T_FUNC_C => true,
        \T_NS_C => true,
        \T_INC => true,
        \T_DEC => true,
    ];

    private function __construct(
        private string $indentUnit,
        private TokenStream $lookaheadStream,
        private FormatOptions $options,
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
        ?FormatOptions $options = null,
    ): string {
        if ($source === '') {
            return '';
        }

        $opts = $options ?? new FormatOptions(tabSize: $tabSize, insertSpaces: $insertSpaces);

        /** @var list<PhpToken> $initialTokens */
        $initialTokens = PhpToken::tokenize($source);
        if (self::hasMixedHtml($initialTokens) || ! self::hasBalancedDelimiters($initialTokens)) {
            return $source;
        }

        $working = $source;
        if ($opts->sortImports !== false) {
            $working = ImportSorter::sort($working, $opts->sortImports);
        }
        if ($opts->sortProperties !== false) {
            $working = ClassPropertySorter::sort($working, $opts->sortProperties);
        }
        if ($opts->sortMethods !== false) {
            $working = ClassMethodSorter::sort($working, $opts->sortMethods);
        }
        if ($opts->shouldRemoveNewParentheses()) {
            $working = NewParenSimplifier::simplify($working);
        }
        if ($opts->primaryConstructorBody !== 'preserve') {
            $working = PrimaryConstructorFormatter::normalizeBody($working, $opts->primaryConstructorBody);
        }

        /** @var list<PhpToken> $rawTokens */
        $rawTokens = $working === $source ? $initialTokens : PhpToken::tokenize($working);
        $formatter = new self($opts->indentUnit(), TokenStream::fromTokens($working, $rawTokens, $filePath), $opts);
        $items = self::normalizeTokens($rawTokens);

        if ($items === null || $items === []) {
            return $source;
        }

        $formatted = $formatter->emit($items);
        if ($opts->maxLineLength !== false) {
            $formatted = LineWrapper::wrap(
                $formatted,
                $opts->maxLineLength,
                $opts->indentUnit(),
                $opts->primaryConstructorBrace,
            );
        }

        $transpiled = Lang::transpileWithMap($formatted, $filePath, tolerant: true);
        if ($transpiled->hasErrors()) {
            return $source;
        }

        try {
            if (StreamWrapper::getParser()->parse($transpiled->code) === null) {
                return $source;
            }
        } catch (PhpParserError) {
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
        ?FormatOptions $options = null,
    ): array {
        $formatted = self::format($source, $filePath, $tabSize, $insertSpaces, $options);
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
        ?FormatOptions $options = null,
    ): array {
        $effectiveOptions = $options?->withoutRangeUnsafeTransforms();
        $formatted = self::format($source, $filePath, $tabSize, $insertSpaces, $effectiveOptions);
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
                    'end' => ['line' => $lastDiff, 'character' => Utf16::length($origLines[$lastDiff])],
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

        /** @var list<FmtStackFrame> $stack */
        $stack = [];
        $indentLevel = 0;
        $currentLineIndent = 0;
        $continuationActive = false;
        /** @var int|null $operatorContIndent */
        $operatorContIndent = null;
        $rootTernaryDepth = 0;

        $atStatementStart = true;
        $pendingClassLike = false;
        $pendingDeclBlock = false;
        $pendingNamedCallable = false;
        $pendingShortNamedDecl = false;
        $pendingClosureOrFn = false;
        $pendingPropertyHook = false;
        $pendingDeclare = false;
        $pendingDeclareStmt = false;
        $pendingFileUseStmt = false;
        $pendingImport = false;
        $pendingTypeAlias = false;
        $pendingNew = false;
        $pendingDo = false;
        $justClosedCallableParen = false;
        $justClosedCallableOnly = false;
        $justClosedTemplateDecl = false;
        $justSawCaseOrDefault = false;
        $inReturnType = false;
        $inAliasRhs = false;
        $inPropertyType = false;
        $inTypedLocal = false;
        $inMutates = false;
        $inExtendsOrImplements = false;
        $inHeaderBeforeBrace = false;
        $forceSameLineBrace = false;
        $prevWasDeclBlockClose = false;
        $prevClosedDoBlock = false;
        $prevWasDeclareStmt = false;
        $prevWasNamespaceStmt = false;
        $prevWasFileUseStmt = false;
        $prevWasAliasStmt = false;
        $prevWasOpenTag = false;
        $prevWasCommentOrAttr = false;
        /** @var 'none'|'other'|'use_or_alias'|'enum_case'|'const'|'property' $prevClassMemberKind */
        $prevClassMemberKind = 'none';
        /** @var 'other'|'use_or_alias'|'enum_case'|'const'|'property' $currentStmtKind */
        $currentStmtKind = 'other';
        $pendingNamespaceStmt = false;
        $lastAmpWasByRef = false;
        $lastSignWasUnary = false;
        $lastIncDecWasPrefix = false;
        $lastConditionalQuestion = false;
        $prevWasIdentName = false;

        /** @var FmtToken|null $prev */
        $prev = null;
        /** @var FmtToken|null $prev2 */
        $prev2 = null;
        /** @var FmtToken|null $prevSig */
        $prevSig = null;

        $hasPipeTokenConst = \defined('T_PIPE');
        $pipeTokenId = $hasPipeTokenConst ? (int) \constant('T_PIPE') : -1;

        for ($i = 0; $i < $count; $i++) {
            $item = $items[$i];
            $tok = $item['tok'];
            $text = $item['text'];
            $isPipe = $item['isPipe'] || ($hasPipeTokenConst && $tok->id === $pipeTokenId);
            $nextItem = ($i + 1 < $count) ? $items[$i + 1] : null;

            $stackCount = \count($stack);
            $topFrame = $stackCount > 0 ? $stack[$stackCount - 1] : null;
            $topKind = $topFrame !== null ? $topFrame['kind'] : null;
            $topMultiline = $topFrame !== null && $topFrame['multiline'];
            $topCondState = ($topFrame !== null && $topKind === 'type_paren')
                ? $topFrame['condState']
                : 'none';
            $activeTernaryDepth = $topFrame !== null ? $topFrame['ternaryDepth'] : $rootTernaryDepth;

            $prevCondQuestion = $lastConditionalQuestion;
            $currIsCondQuestion = $text === '?'
                && $topKind === 'type_paren'
                && $topCondState === 'after_is'
                && $prev !== null
                && strtolower($prev['text']) !== 'is'
                && strtolower($prev['text']) !== 'not';
            $currIsCondCoalesce = $tok->id === \T_COALESCE
                && $topKind === 'type_paren'
                && $topCondState === 'after_is'
                && $prev !== null
                && strtolower($prev['text']) !== 'is'
                && strtolower($prev['text']) !== 'not';
            $currIsCondColon = $text === ':'
                && $topKind === 'type_paren'
                && $topCondState === 'after_q'
                && ! $justClosedCallableOnly;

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

            $isAfterMemberOp = $prev !== null && (
                $prev['tok']->id === \T_OBJECT_OPERATOR
                || $prev['tok']->id === \T_NULLSAFE_OBJECT_OPERATOR
                || $prev['tok']->id === \T_DOUBLE_COLON
            );
            $isMethodDeclName = $pendingNamedCallable && $prev !== null && (
                $prev['tok']->id === \T_FUNCTION
                || ($prev['text'] === '&' && $prev2 !== null && $prev2['tok']->id === \T_FUNCTION)
            );
            $isNamedArgLabel = $activeTernaryDepth === 0
                && $nextItem !== null
                && $nextItem['text'] === ':'
                && ! $nextItem['spaceBefore']
                && $nextItem['newlinesBefore'] === 0
                && ($topKind === 'paren' || $topKind === 'attr');
            $isGluedHyphenType = $nextItem !== null
                && $nextItem['text'] === '-'
                && ! $nextItem['spaceBefore']
                && $nextItem['newlinesBefore'] === 0;
            $isIdentName = $isAfterMemberOp || $isMethodDeclName || $isNamedArgLabel;

            if (
                $atStatementStart
                && ! $inClasslike
                && ! $inGeneric
                && $topKind !== 'shape'
                && $topKind !== 'import_brace'
                && $topKind !== 'attr'
                && ! $inTypeSlot
                && $this->isTypedLocalAt($items, $i)
            ) {
                $inTypedLocal = true;
                $inTypeSlot = true;
            }

            $isOpeningGeneric = false;
            $isTemplateDeclOpen = false;
            if ($text === '<' && ! $inAttr) {
                if (
                    ($pendingClassLike && ! $inExtendsOrImplements)
                    || $pendingNamedCallable
                    || $pendingClosureOrFn
                    || $pendingTypeAlias
                    || ($atStatementStart && self::isShorthandGenericArrowAt($items, $i, $count))
                    || ($prev !== null && ($prev['text'] === '=' || $prev['text'] === ',' || $prev['text'] === '(' || $prev['text'] === '[' || $prev['text'] === '?' || $prev['text'] === ':' || $prev['tok']->id === \T_RETURN || $prev['tok']->id === \T_DOUBLE_ARROW || $prev['tok']->id === \T_COALESCE || $prev['tok']->id === \T_STATIC) && self::isShorthandGenericArrowAt($items, $i, $count))
                ) {
                    $isOpeningGeneric = true;
                    $isTemplateDeclOpen = true;
                } elseif (
                    $inTypeSlot
                    || $inMutates
                    || $inExtendsOrImplements
                    || ($prev2 !== null && ($prev2['tok']->id === \T_NEW || $prev2['tok']->id === \T_EXTENDS || $prev2['tok']->id === \T_IMPLEMENTS || $prev2['tok']->id === \T_USE))
                    || ($prev !== null && self::looksLikeGenericCallAngle($prev, $prev2, $items, $i, $count))
                ) {
                    $isOpeningGeneric = true;
                }
            }

            $insideHeaderSubDelim = ($topKind === 'callable_paren' && $topFrame !== null && ! $topFrame['seenVarOrEq'])
                || $topKind === 'generic_args'
                || $topKind === 'generic_decl'
                || $topKind === 'shape'
                || $topKind === 'type_paren';

            $isClosingGeneric = ($text === '>' || $tok->id === \T_SR) && $inGeneric;
            $isShapeOpen = $text === '{'
                && $inTypeSlot
                && ! $pendingClassLike
                && ! $pendingPropertyHook
                && ! $pendingImport
                && $prev !== null
                && (TokenStream::isNameToken($prev['tok']) || TokenStream::isIdentifierLike($prev['tok']) || isset(TphpSyntax::SHAPE_BASE_WORDS[strtolower($prev['text'])]))
                && (
                    $insideHeaderSubDelim
                    || (! $inHeaderBeforeBrace && ! $inReturnType)
                    || ($inReturnType && $this->isReturnShapeOpenAt($prev, $item))
                );
            $isAllmanBrace = $text === '{'
                && $inHeaderBeforeBrace
                && ! $isShapeOpen
                && ! $pendingImport
                && ! $pendingFileUseStmt
                && ! self::isEmptyBracesAhead($items, $i, $count);
            $isEmptyBracePair = $text === '{'
                && ! $isShapeOpen
                && ! $pendingImport
                && ! $pendingFileUseStmt
                && self::isEmptyBracesAhead($items, $i, $count);

            $isClosingBlockBrace = $text === '}' && ($topKind === 'block' || $topKind === 'classlike' || $topKind === 'hook' || $topKind === 'shape' || $topKind === 'import_brace');
            $isClosingMultiline = false;
            if (
                ($isClosingBlockBrace && $topKind !== 'shape' && $topKind !== 'import_brace' && $topMultiline)
                || ($text === ')' && $topMultiline && ($topKind === 'paren' || $topKind === 'callable_paren' || $topKind === 'use_paren' || $topKind === 'type_paren'))
                || ($text === ']' && $topMultiline && $topKind === 'bracket')
                || ($isClosingGeneric && $topMultiline)
                || ($text === '}' && $topKind === 'shape' && $topMultiline)
            ) {
                $isClosingMultiline = true;
            }

            $isSameLineControlCont = $prev !== null
                && $prev['text'] === '}'
                && ! $isIdentName
                && (
                    $tok->id === \T_ELSE
                    || $tok->id === \T_ELSEIF
                    || $tok->id === \T_CATCH
                    || $tok->id === \T_FINALLY
                    || ($tok->id === \T_WHILE && $prevClosedDoBlock)
                );

            $isTrailingInlineComment = ($tok->id === \T_COMMENT || $tok->id === \T_DOC_COMMENT)
                && $item['newlinesBefore'] === 0
                && $prev !== null
                && $prev['tok']->id !== \T_OPEN_TAG;

            $isStatementSemicolon = $text === ';'
                && $prev !== null
                && $topKind !== 'paren'
                && $topKind !== 'declare_paren'
                && $prev['tok']->id !== \T_OPEN_TAG
                && $prev['text'] !== ';'
                && $prev['text'] !== '{';

            $needNewline = false;
            $wantBlankLine = false;

            if ($prev !== null) {
                $prevIsComment = $prev['tok']->id === \T_COMMENT || $prev['tok']->id === \T_DOC_COMMENT;

                if (
                    $isSameLineControlCont
                    || $isTrailingInlineComment
                    || ($text === '{' && ($forceSameLineBrace || $isEmptyBracePair) && ! $isShapeOpen && ! $prevIsComment)
                ) {
                    $needNewline = false;
                } elseif ($isAllmanBrace) {
                    $needNewline = true;
                } elseif ($text === '}' && ($topKind === 'block' || $topKind === 'classlike' || ($topKind === 'hook' && $topMultiline))) {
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
                } elseif ($prev['text'] === '{' && ($topKind === 'block' || $topKind === 'classlike' || ($topKind === 'hook' && $topMultiline)) && $text !== '}') {
                    $needNewline = true;
                } elseif ($prev['text'] === ';' && $topKind !== 'paren' && $topKind !== 'declare_paren' && ! ($topKind === 'hook' && ! $topMultiline)) {
                    $needNewline = true;
                } elseif ($prev['tok']->id === \T_OPEN_TAG) {
                    $needNewline = true;
                    $wantBlankLine = $text !== '}' && $tok->id !== \T_COMMENT && $tok->id !== \T_DOC_COMMENT;
                }

                if ($isSameLineControlCont || $isTrailingInlineComment) {
                    $needNewline = false;
                    $wantBlankLine = false;
                } elseif ($prev['tok']->id === \T_OPEN_TAG && $tok->id !== \T_CLOSE_TAG) {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif ($prevWasDeclareStmt && ! $prevWasCommentOrAttr && $tok->id !== \T_DECLARE && $text !== '}') {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif ($prevWasNamespaceStmt && ! $prevWasCommentOrAttr && $text !== '}') {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif ($prevWasFileUseStmt && ! $prevWasCommentOrAttr && $tok->id !== \T_USE && ! \in_array($text, ['}', ';', ',', ')', ']'], true)) {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif (
                    $topKind === null
                    && $prevWasDeclBlockClose
                    && ! $prevWasCommentOrAttr
                    && ! \in_array($text, ['}', ';', ',', ')', ']'], true)
                ) {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif ($topKind === null && $prevWasAliasStmt && ! $prevWasCommentOrAttr && ! self::startsImportOrTypeAlias($items, $i, $count) && $text !== '}') {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif ($topKind === null && $atStatementStart && ! $prevWasOpenTag && ! $prevWasCommentOrAttr && self::startsMajorDeclaration($items, $i, $count)) {
                    $needNewline = true;
                    $wantBlankLine = true;
                } elseif (
                    $inClasslike
                    && $prevClassMemberKind !== 'none'
                    && ! $prevWasCommentOrAttr
                    && ! \in_array($text, ['}', ';', ',', ')', ']'], true)
                ) {
                    $nextIsUseOrAlias = self::startsImportOrTypeAlias($items, $i, $count) || $tok->id === \T_USE;
                    $nextMemberKind = $nextIsUseOrAlias ? 'use_or_alias' : self::classifyClassMemberStart($items, $i, $count);
                    $compactConstants = ! $this->options->blankLineBetweenConstants && $prevClassMemberKind === 'const' && $nextMemberKind === 'const';
                    $compactProperties = ! $this->options->blankLineBetweenProperties && $prevClassMemberKind === 'property' && $nextMemberKind === 'property';
                    $sameCompactGroup = ($prevClassMemberKind === 'use_or_alias' && $nextIsUseOrAlias)
                        || (! $this->options->blankLineBetweenEnumCases && $prevClassMemberKind === 'enum_case' && $tok->id === \T_CASE)
                        || $compactConstants
                        || $compactProperties;

                    if ($compactConstants || $compactProperties) {
                        $wantBlankLine = false;
                    } elseif (! $sameCompactGroup) {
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

                if ($isStatementSemicolon) {
                    if ($this->options->multilineSemicolon === 'same_line' && ! $prevIsComment) {
                        $needNewline = false;
                        $wantBlankLine = false;
                    } elseif ($this->options->multilineSemicolon === 'new_line' && $continuationActive) {
                        $needNewline = true;
                        $wantBlankLine = false;
                    }
                }
            }

            $closingLineIndent = null;
            if ($isClosingMultiline && $needNewline && $stack !== []) {
                $topEntry = $stack[\count($stack) - 1];
                if ($topEntry['indentAdded']) {
                    $closingLineIndent = $topEntry['closingIndent'];
                    $indentLevel = $topEntry['prevIndentLevel'];
                    $continuationActive = $topEntry['prevContinuation'];
                    $operatorContIndent = $topEntry['prevOperatorContIndent'];
                    $topEntry['indentAdded'] = false;
                    $stack[\count($stack) - 1] = $topEntry;
                }
            }

            if ($needNewline && ! $isClosingMultiline && $continuationActive && ($text === ';' || $text === '}' || $text === ')' || $text === ']')) {
                $continuationActive = false;
            }

            $isChainContinuation = $needNewline
                && $prevSig !== null
                && $prevSig['text'] !== ';'
                && $prevSig['text'] !== '{'
                && (
                    $tok->id === \T_OBJECT_OPERATOR
                    || $tok->id === \T_NULLSAFE_OBJECT_OPERATOR
                    || $isPipe
                );

            $isOperatorContinuation = $needNewline
                && ! $isChainContinuation
                && self::isOperatorContinuationLine(
                    $prevSig,
                    $item,
                    $inTypeSlot,
                    $inPropertyType,
                    $inReturnType,
                    $inAliasRhs,
                    $inMutates,
                    $isOpeningGeneric,
                    $isClosingGeneric,
                    $justClosedCallableParen,
                    $currIsCondQuestion || $currIsCondCoalesce,
                    $currIsCondColon,
                    $activeTernaryDepth,
                    $topKind,
                    $topMultiline,
                );

            $currIsByRefAmp = $text === '&';
            $currIsUnarySign = ($text === '-' || $text === '+')
                && ! self::canEndValueExpr($prevSig);
            $currIncDecIsPrefix = ($tok->id === \T_INC || $tok->id === \T_DEC)
                && ($needNewline || ! self::canEndValueExpr($prevSig));
            $emittedText = $currIsCondCoalesce ? '? ?' : $text;

            if ($needNewline) {
                $continuationBase = ($topFrame !== null && ! $topFrame['multiline'] && $topKind === 'paren')
                    ? max($indentLevel, $topFrame['closingIndent'])
                    : $indentLevel;

                if ($isChainContinuation) {
                    $continuationActive = true;
                    $effectiveIndent = $closingLineIndent ?? (($operatorContIndent ?? $continuationBase) + 1);
                } elseif ($isOperatorContinuation) {
                    $continuationActive = false;
                    $effectiveIndent = $closingLineIndent ?? ($continuationBase + 1);
                    $operatorContIndent = $effectiveIndent;
                } else {
                    if (! $isClosingMultiline && ($atStatementStart || $text === '}' || ($prev !== null && $prev['text'] === ';'))) {
                        $continuationActive = false;
                        $operatorContIndent = null;
                    }

                    if (
                        $closingLineIndent === null
                        && ($tok->id === \T_COMMENT || $tok->id === \T_DOC_COMMENT)
                        && $prevSig !== null
                        && $prevSig['text'] !== ';'
                        && $prevSig['text'] !== '{'
                        && $prevSig['tok']->id !== \T_OPEN_TAG
                    ) {
                        $nextNonComment = self::peekNextNonComment($items, $i + 1, $count);
                        if (
                            $nextNonComment !== null
                            && $nextNonComment['text'] !== ';'
                            && $nextNonComment['text'] !== '}'
                            && (
                                $operatorContIndent !== null
                                || $nextNonComment['tok']->id === \T_OBJECT_OPERATOR
                                || $nextNonComment['tok']->id === \T_NULLSAFE_OBJECT_OPERATOR
                                || $nextNonComment['isPipe']
                                || ($hasPipeTokenConst && $nextNonComment['tok']->id === $pipeTokenId)
                                || self::isOperatorContinuationLine(
                                    $prevSig,
                                    $nextNonComment,
                                    $inTypeSlot,
                                    $inPropertyType,
                                    $inReturnType,
                                    $inAliasRhs,
                                    $inMutates,
                                    false,
                                    false,
                                    $justClosedCallableParen,
                                    false,
                                    false,
                                    $activeTernaryDepth,
                                    $topKind,
                                    $topMultiline,
                                )
                            )
                        ) {
                            $effectiveIndent = $operatorContIndent ?? ($continuationBase + 1);
                        } else {
                            $effectiveIndent = $indentLevel;
                        }
                    } else {
                        $effectiveIndent = $closingLineIndent ?? $indentLevel;
                    }
                }

                $nlCount = $wantBlankLine ? 2 : 1;
                if ($prev !== null && $prev['tok']->id === \T_OPEN_TAG) {
                    $nlCount = 2;
                }
                $out .= str_repeat("\n", $nlCount);

                $currentLineIndent = max(0, $effectiveIndent);
                $indentStr = str_repeat($this->indentUnit, $currentLineIndent);

                if ($tok->id === \T_DOC_COMMENT) {
                    $out .= self::formatDocComment($text, $indentStr, $this->options->multilineDocblocks);
                } elseif ($tok->id === \T_COMMENT && str_starts_with($text, '/*')) {
                    $out .= self::reindentBlockComment($text, $indentStr);
                } else {
                    $out .= $indentStr . $emittedText;
                }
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
                        $inDeclare,
                        $inMutates,
                        $activeTernaryDepth,
                        $pendingNamedCallable,
                        $pendingClosureOrFn,
                        $pendingImport,
                        $topKind,
                        $lastAmpWasByRef,
                        $lastSignWasUnary,
                        $lastIncDecWasPrefix,
                        $currIsCondQuestion || $currIsCondCoalesce,
                        $currIsCondColon,
                        $prevCondQuestion,
                        $prevWasIdentName,
                        $justClosedCallableParen,
                        $this->options,
                    );
                    if ($space) {
                        $out .= ' ';
                    }
                }
                $out .= $emittedText;
            }

            if ($tok->id === \T_DOC_COMMENT || $tok->id === \T_COMMENT) {
                if (! $isTrailingInlineComment) {
                    $prevWasCommentOrAttr = true;
                }
                $lastAmpWasByRef = false;
                $lastSignWasUnary = false;
                $lastIncDecWasPrefix = false;
                $lastConditionalQuestion = false;
                $prevWasIdentName = false;
                $prev = $item;

                continue;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $stack[] = [
                    'kind' => 'attr',
                    'multiline' => $nextItem !== null && $nextItem['newlinesBefore'] > 0,
                    'indentAdded' => false,
                    'prevIndentLevel' => 0,
                    'prevContinuation' => false,
                    'prevOperatorContIndent' => $operatorContIndent,
                    'prevPendingClassLike' => false,
                    'prevPendingDeclBlock' => false,
                    'prevInHeaderBeforeBrace' => false,
                    'prevForceSameLineBrace' => false,
                    'prevInExtendsOrImplements' => false,
                    'closingIndent' => 0,
                    'seenVarOrEq' => false,
                    'expectBound' => false,
                    'condState' => 'none',
                    'isDecl' => false,
                    'isDo' => false,
                    'ternaryDepth' => 0,
                ];
                $operatorContIndent = null;
                $prevWasCommentOrAttr = true;
                $prevWasIdentName = false;
                $prev2 = $prev;
                $prev = $item;
                $prevSig = $prev;

                continue;
            }

            $prevWasOpenTag = $tok->id === \T_OPEN_TAG;
            $prevWasCommentOrAttr = false;
            $prevWasDeclareStmt = false;
            $prevWasNamespaceStmt = false;
            $prevWasFileUseStmt = false;
            $prevWasAliasStmt = false;
            $prevWasDeclBlockClose = false;
            $prevClosedDoBlock = false;
            $prevClassMemberKind = 'none';

            if (! $inAttr && $tok->id !== \T_NEW && $tok->id !== \T_READONLY && ! isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id])) {
                $pendingNew = false;
            }

            if (! $isIdentName && ! $inTypeSlot && $tok->id === \T_NAMESPACE) {
                $pendingNamespaceStmt = true;
                $atStatementStart = false;
            } elseif ($text === ';') {
                if ($pendingDeclareStmt && $topKind === null) {
                    $prevWasDeclareStmt = true;
                    $pendingDeclareStmt = false;
                } elseif ($pendingNamespaceStmt && $topKind === null) {
                    $prevWasNamespaceStmt = true;
                    $pendingNamespaceStmt = false;
                } elseif ($pendingFileUseStmt && $topKind === null) {
                    $prevWasFileUseStmt = true;
                    $pendingFileUseStmt = false;
                } elseif (($pendingShortNamedDecl || ($pendingClassLike && $pendingDeclBlock)) && $topKind === null) {
                    $prevWasDeclBlockClose = true;
                    $pendingShortNamedDecl = false;
                } else {
                    $prevWasAliasStmt = $currentStmtKind === 'use_or_alias';
                }

                if ($inClasslike) {
                    $prevClassMemberKind = $currentStmtKind;
                }
                $currentStmtKind = 'other';
                $atStatementStart = true;
                $pendingClassLike = false;
                $pendingDeclBlock = false;
                $pendingNamedCallable = false;
                $pendingClosureOrFn = false;
                $pendingPropertyHook = false;
                $pendingDeclare = false;
                $pendingImport = false;
                $pendingTypeAlias = false;
                $pendingNew = false;
                $pendingDo = false;
                $justClosedCallableParen = false;
                $justClosedCallableOnly = false;
                $justClosedTemplateDecl = false;
                $justSawCaseOrDefault = false;
                $inReturnType = false;
                $inAliasRhs = false;
                $inPropertyType = false;
                $inTypedLocal = false;
                $inMutates = false;
                $inExtendsOrImplements = false;
                $inHeaderBeforeBrace = false;
                $forceSameLineBrace = false;
                $continuationActive = false;
                $operatorContIndent = null;

                if ($stack !== []) {
                    $tIdx = \count($stack) - 1;
                    $tFrame = $stack[$tIdx];
                    $tFrame['ternaryDepth'] = 0;
                    $stack[$tIdx] = $tFrame;
                } else {
                    $rootTernaryDepth = 0;
                }
            } elseif ($text === '{') {
                $kind = 'block';
                if (
                    $pendingImport
                    || ($pendingFileUseStmt && ! $isShapeOpen && self::isSingleLineSimpleBraceAhead($items, $i, $count))
                ) {
                    $kind = 'import_brace';
                } elseif ($isShapeOpen) {
                    $kind = 'shape';
                } elseif ($pendingClassLike) {
                    $kind = 'classlike';
                } elseif (
                    ! $pendingClosureOrFn
                    && (
                        ($pendingPropertyHook && $inClasslike)
                        || ($topKind === 'callable_paren' && $topFrame !== null && $topFrame['seenVarOrEq'] && self::looksLikePropertyHookBraceAhead($items, $i, $count))
                    )
                ) {
                    $kind = 'hook';
                }

                if ($kind === 'hook') {
                    $isMultiline = ! $isEmptyBracePair && ! self::isSingleLineSimpleBraceAhead($items, $i, $count);
                } elseif ($kind === 'import_brace' || $isEmptyBracePair) {
                    $isMultiline = false;
                } else {
                    $isMultiline = $nextItem !== null && ($nextItem['newlinesBefore'] > 0 || $kind === 'block' || $kind === 'classlike');
                }

                $indentAdded = $isMultiline;
                $prevIndentLevel = $indentLevel;
                $prevContinuation = $continuationActive;
                $prevOperatorContIndent = $operatorContIndent;
                $closingIndent = $currentLineIndent;
                if ($indentAdded) {
                    $indentLevel = $currentLineIndent + 1;
                    $continuationActive = false;
                }
                $operatorContIndent = null;

                $isOuterDeclBrace = $kind !== 'shape'
                    && $kind !== 'import_brace'
                    && $kind !== 'hook'
                    && $pendingDeclBlock
                    && ($topKind === null || $topKind === 'classlike');

                $stack[] = [
                    'kind' => $kind,
                    'multiline' => $isMultiline,
                    'indentAdded' => $indentAdded,
                    'prevIndentLevel' => $prevIndentLevel,
                    'prevContinuation' => $prevContinuation,
                    'prevOperatorContIndent' => $prevOperatorContIndent,
                    'prevPendingClassLike' => false,
                    'prevPendingDeclBlock' => false,
                    'prevInHeaderBeforeBrace' => false,
                    'prevForceSameLineBrace' => false,
                    'prevInExtendsOrImplements' => false,
                    'closingIndent' => $closingIndent,
                    'seenVarOrEq' => false,
                    'expectBound' => false,
                    'condState' => 'none',
                    'isDecl' => $isOuterDeclBrace,
                    'isDo' => $kind === 'block' && $pendingDo,
                    'ternaryDepth' => 0,
                ];

                if ($kind !== 'shape' && $kind !== 'import_brace') {
                    $pendingClassLike = false;
                    if ($isOuterDeclBrace) {
                        $pendingDeclBlock = false;
                        $inHeaderBeforeBrace = false;
                        $forceSameLineBrace = false;
                    }
                    $pendingNamedCallable = false;
                    $pendingClosureOrFn = false;
                    $pendingPropertyHook = false;
                    $pendingDo = false;
                    $inReturnType = false;
                    $inAliasRhs = false;
                    $inPropertyType = false;
                    $inTypedLocal = false;
                    $inMutates = false;
                    $inExtendsOrImplements = false;
                    $atStatementStart = true;
                    $prevClassMemberKind = 'none';
                    $currentStmtKind = 'other';
                    $continuationActive = false;
                }
            } elseif ($text === '}') {
                $popped = $stack !== [] ? array_pop($stack) : null;
                if ($popped !== null) {
                    if ($popped['indentAdded']) {
                        $indentLevel = $popped['prevIndentLevel'];
                        $continuationActive = $popped['prevContinuation'];
                    }
                    $operatorContIndent = $popped['isDecl'] ? null : $popped['prevOperatorContIndent'];
                }

                $newTop = $stack !== [] ? $stack[\count($stack) - 1]['kind'] : null;
                if ($popped !== null && ($popped['kind'] === 'import_brace' || $popped['kind'] === 'shape')) {
                    $atStatementStart = false;
                } else {
                    $atStatementStart = true;
                    $prevClosedDoBlock = $popped !== null && $popped['isDo'];
                    if ($newTop === 'classlike' && $popped !== null && ($popped['isDecl'] || $popped['kind'] === 'hook')) {
                        $prevClassMemberKind = 'other';
                    } elseif ($newTop === null && $popped !== null && $popped['isDecl']) {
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
                    $justClosedCallableParen
                    && $prev !== null
                    && $prev['tok']->id === \T_USE
                ) {
                    $kind = 'use_paren';
                } elseif (
                    $pendingNamedCallable
                    || $pendingClosureOrFn
                    || $justClosedTemplateDecl
                    || ($pendingClassLike && ! $inExtendsOrImplements && $pendingDeclBlock)
                    || ($prev !== null && isset(TphpSyntax::CALLABLE_KEYWORDS[strtolower($prev['text'])]) && $inTypeSlot)
                    || ($prev !== null && strtolower($prev['text']) === 'set' && ($inClasslike || $topKind === 'hook'))
                ) {
                    $kind = 'callable_paren';
                } elseif ($inTypeSlot) {
                    $kind = 'type_paren';
                }

                $isMultiline = $nextItem !== null && $nextItem['newlinesBefore'] > 0;
                $indentAdded = $isMultiline;
                $prevIndentLevel = $indentLevel;
                $prevContinuation = $continuationActive;
                $prevOperatorContIndent = $operatorContIndent;
                $closingIndent = $currentLineIndent;
                if ($indentAdded) {
                    $indentLevel = $currentLineIndent + 1;
                    $continuationActive = false;
                }
                $operatorContIndent = null;

                $stack[] = [
                    'kind' => $kind,
                    'multiline' => $isMultiline,
                    'indentAdded' => $indentAdded,
                    'prevIndentLevel' => $prevIndentLevel,
                    'prevContinuation' => $prevContinuation,
                    'prevOperatorContIndent' => $prevOperatorContIndent,
                    'prevPendingClassLike' => $pendingClassLike,
                    'prevPendingDeclBlock' => $pendingDeclBlock,
                    'prevInHeaderBeforeBrace' => $inHeaderBeforeBrace,
                    'prevForceSameLineBrace' => $forceSameLineBrace,
                    'prevInExtendsOrImplements' => $inExtendsOrImplements,
                    'closingIndent' => $closingIndent,
                    'seenVarOrEq' => false,
                    'expectBound' => false,
                    'condState' => 'none',
                    'isDecl' => false,
                    'isDo' => false,
                    'ternaryDepth' => 0,
                ];

                $pendingClassLike = false;
                $pendingDeclBlock = false;
                $inHeaderBeforeBrace = false;
                $forceSameLineBrace = false;
                $inExtendsOrImplements = false;
                $pendingNamedCallable = false;
                $pendingClosureOrFn = false;
                $justClosedCallableParen = false;
                $justClosedCallableOnly = false;
                $justClosedTemplateDecl = false;
                $atStatementStart = false;
            } elseif ($text === ')') {
                $popped = $stack !== [] ? array_pop($stack) : null;
                if ($popped !== null) {
                    if ($popped['indentAdded']) {
                        $indentLevel = $popped['prevIndentLevel'];
                        $continuationActive = $popped['prevContinuation'];
                    }
                    $operatorContIndent = $popped['prevOperatorContIndent'];
                    $pendingClassLike = $popped['prevPendingClassLike'];
                    $pendingDeclBlock = $popped['prevPendingDeclBlock'];
                    $inHeaderBeforeBrace = $popped['prevInHeaderBeforeBrace'];
                    $forceSameLineBrace = $popped['prevForceSameLineBrace'];
                    $inExtendsOrImplements = $popped['prevInExtendsOrImplements'];

                    if ($popped['kind'] === 'callable_paren' || $popped['kind'] === 'type_paren' || $popped['kind'] === 'use_paren') {
                        if (! $pendingClassLike) {
                            $justClosedCallableParen = true;
                            $justClosedCallableOnly = $popped['kind'] === 'callable_paren' || $popped['kind'] === 'use_paren';
                        }
                        if (($popped['kind'] === 'callable_paren' || $popped['kind'] === 'use_paren') && $popped['multiline'] && $inHeaderBeforeBrace) {
                            if (! ($pendingClassLike && PrimaryConstructorFormatter::shouldForceNewLineBrace($this->options->primaryConstructorBrace))) {
                                $inHeaderBeforeBrace = false;
                                $forceSameLineBrace = true;
                            }
                        }
                    } elseif ($popped['kind'] === 'paren' && $popped['multiline'] && $pendingClassLike && $inExtendsOrImplements && $inHeaderBeforeBrace) {
                        if (! PrimaryConstructorFormatter::shouldForceNewLineBrace($this->options->primaryConstructorBrace)) {
                            $inHeaderBeforeBrace = false;
                            $forceSameLineBrace = true;
                        }
                    }
                }
                $atStatementStart = false;
            } elseif ($text === '[') {
                $isMultiline = $nextItem !== null && $nextItem['newlinesBefore'] > 0;
                $indentAdded = $isMultiline;
                $prevIndentLevel = $indentLevel;
                $prevContinuation = $continuationActive;
                $prevOperatorContIndent = $operatorContIndent;
                $closingIndent = $currentLineIndent;
                if ($indentAdded) {
                    $indentLevel = $currentLineIndent + 1;
                    $continuationActive = false;
                }
                $operatorContIndent = null;
                $stack[] = [
                    'kind' => 'bracket',
                    'multiline' => $isMultiline,
                    'indentAdded' => $indentAdded,
                    'prevIndentLevel' => $prevIndentLevel,
                    'prevContinuation' => $prevContinuation,
                    'prevOperatorContIndent' => $prevOperatorContIndent,
                    'prevPendingClassLike' => false,
                    'prevPendingDeclBlock' => false,
                    'prevInHeaderBeforeBrace' => false,
                    'prevForceSameLineBrace' => false,
                    'prevInExtendsOrImplements' => false,
                    'closingIndent' => $closingIndent,
                    'seenVarOrEq' => false,
                    'expectBound' => false,
                    'condState' => 'none',
                    'isDecl' => false,
                    'isDo' => false,
                    'ternaryDepth' => 0,
                ];
                $atStatementStart = false;
            } elseif ($text === ']') {
                $popped = $stack !== [] ? array_pop($stack) : null;
                if ($popped !== null) {
                    if ($popped['indentAdded']) {
                        $indentLevel = $popped['prevIndentLevel'];
                        $continuationActive = $popped['prevContinuation'];
                    }
                    $operatorContIndent = $popped['prevOperatorContIndent'];
                }
                $atStatementStart = false;
            } elseif ($isOpeningGeneric) {
                $isMultiline = $nextItem !== null && $nextItem['newlinesBefore'] > 0;
                $indentAdded = $isMultiline;
                $prevIndentLevel = $indentLevel;
                $prevContinuation = $continuationActive;
                $prevOperatorContIndent = $operatorContIndent;
                $closingIndent = $currentLineIndent;
                if ($indentAdded) {
                    $indentLevel = $currentLineIndent + 1;
                    $continuationActive = false;
                }
                $operatorContIndent = null;
                $stack[] = [
                    'kind' => $isTemplateDeclOpen ? 'generic_decl' : 'generic_args',
                    'multiline' => $isMultiline,
                    'indentAdded' => $indentAdded,
                    'prevIndentLevel' => $prevIndentLevel,
                    'prevContinuation' => $prevContinuation,
                    'prevOperatorContIndent' => $prevOperatorContIndent,
                    'prevPendingClassLike' => false,
                    'prevPendingDeclBlock' => false,
                    'prevInHeaderBeforeBrace' => false,
                    'prevForceSameLineBrace' => false,
                    'prevInExtendsOrImplements' => false,
                    'closingIndent' => $closingIndent,
                    'seenVarOrEq' => false,
                    'expectBound' => false,
                    'condState' => 'none',
                    'isDecl' => false,
                    'isDo' => false,
                    'ternaryDepth' => 0,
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
                                $indentLevel = $popped['prevIndentLevel'];
                                $continuationActive = $popped['prevContinuation'];
                            }
                            $operatorContIndent = $popped['prevOperatorContIndent'];
                            if ($tKind === 'generic_decl' && $p === $pops - 1) {
                                $justClosedTemplateDecl = true;
                            }
                        }
                    }
                }
                $atStatementStart = false;
            } elseif (! $isIdentName && ! $inTypeSlot && $tok->id === \T_DECLARE) {
                $pendingDeclare = true;
                if ($topKind === null) {
                    $pendingDeclareStmt = true;
                }
                $atStatementStart = false;
            } elseif (! $isIdentName && ! $inTypeSlot && $tok->id === \T_NEW) {
                $pendingNew = true;
                $atStatementStart = false;
            } elseif (! $isIdentName && ! $inTypeSlot && $tok->id === \T_DO) {
                $pendingDo = true;
                $atStatementStart = false;
            } elseif (
                ! $isIdentName
                && ! $inTypeSlot
                && ! $inAttr
                && ! $isGluedHyphenType
                && isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id])
            ) {
                $isAnonClass = $pendingNew;
                $pendingNew = false;
                $pendingClassLike = true;
                $pendingDeclBlock = ! $isAnonClass;
                $inHeaderBeforeBrace = ! $isAnonClass;
                $forceSameLineBrace = false;
                $inPropertyType = false;
                $atStatementStart = false;
            } elseif (
                ! $isIdentName
                && ! $insideHeaderSubDelim
                && ! $inReturnType
                && ! $inAliasRhs
                && ! $inTypedLocal
                && ! $inMutates
                && ! $pendingFileUseStmt
                && ! $pendingImport
                && $tok->id === \T_FUNCTION
            ) {
                $nextNonTrivia = $nextItem;
                $afterAmp = ($nextNonTrivia !== null && $nextNonTrivia['text'] === '&' && $i + 2 < $count) ? $items[$i + 2] : $nextNonTrivia;
                if ($afterAmp !== null && ($afterAmp['text'] === '(' || $afterAmp['text'] === '<')) {
                    $pendingClosureOrFn = true;
                } else {
                    $pendingNamedCallable = true;
                    $pendingDeclBlock = true;
                    $inHeaderBeforeBrace = true;
                    $forceSameLineBrace = false;
                }
                $inPropertyType = false;
                $atStatementStart = false;
            } elseif (! $isIdentName && ! $inTypeSlot && $tok->id === \T_FN) {
                $pendingClosureOrFn = true;
                $inPropertyType = false;
                $atStatementStart = false;
            } elseif (! $isIdentName && ! $inTypeSlot && ($tok->id === \T_EXTENDS || $tok->id === \T_IMPLEMENTS)) {
                $inExtendsOrImplements = true;
                if ($pendingClassLike && $pendingDeclBlock && PrimaryConstructorFormatter::shouldMoveBraceToNewLineOnInheritance($this->options->primaryConstructorBrace)) {
                    $inHeaderBeforeBrace = true;
                    $forceSameLineBrace = false;
                }
                $justClosedCallableParen = false;
                $justClosedCallableOnly = false;
                $atStatementStart = false;
            } elseif (! $isIdentName && ! $inTypeSlot && ($tok->id === \T_CASE || $tok->id === \T_DEFAULT)) {
                if ($inClasslike && $tok->id === \T_CASE && $atStatementStart) {
                    $currentStmtKind = 'enum_case';
                } else {
                    $justSawCaseOrDefault = true;
                }
                $atStatementStart = false;
            } elseif (
                ! $isIdentName
                && ! $insideHeaderSubDelim
                && ! $inReturnType
                && ! $inAliasRhs
                && ! $inTypedLocal
                && ! $inMutates
                && $inClasslike
                && $tok->id === \T_CONST
            ) {
                $currentStmtKind = 'const';
                $inPropertyType = true;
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
                    $currentStmtKind = 'property';
                }
                $inPropertyType = false;
                $inTypedLocal = false;
                $atStatementStart = false;
            } elseif (! $isIdentName && ! $inTypeSlot && ! $isGluedHyphenType && TphpSyntax::isModifierToken($tok) && $inClasslike) {
                $inPropertyType = true;
                $atStatementStart = false;
            } elseif ($atStatementStart && $tok->id === \T_STRING && strtolower($tok->text) === 'import' && $nextItem !== null && strtolower($nextItem['text']) === 'type') {
                $pendingImport = true;
                $currentStmtKind = 'use_or_alias';
                $atStatementStart = false;
            } elseif ($atStatementStart && $tok->id === \T_STRING && strtolower($tok->text) === 'type' && $nextItem !== null && TokenStream::isIdentifierLike($nextItem['tok'])) {
                $pendingTypeAlias = true;
                $currentStmtKind = 'use_or_alias';
                $atStatementStart = false;
            } elseif ($atStatementStart && ($directive = self::classifyFeatureStatementStart($tok, $nextItem, $inClasslike)) !== null) {
                if ($directive->pendingDeclBlock) {
                    $pendingDeclBlock = true;
                }
                if ($directive->forceSameLineBrace) {
                    $forceSameLineBrace = true;
                }
                $atStatementStart = false;
            } elseif (! $isIdentName && ! $inTypeSlot && $atStatementStart && $tok->id === \T_USE) {
                if ($inClasslike) {
                    $currentStmtKind = 'use_or_alias';
                } elseif ($topKind === null && ($nextItem === null || $nextItem['text'] !== '(')) {
                    $pendingFileUseStmt = true;
                }
                $atStatementStart = false;
            } elseif ($tok->text === '?' && ! $inTypeSlot && ! $inPropertyType && ! $inReturnType && ! $inAliasRhs && $topKind !== 'shape' && ! $justClosedCallableParen) {
                if ($stack !== []) {
                    $tIdx = \count($stack) - 1;
                    $tFrame = $stack[$tIdx];
                    $tFrame['ternaryDepth']++;
                    $stack[$tIdx] = $tFrame;
                } else {
                    $rootTernaryDepth++;
                }
                $atStatementStart = false;
            } elseif ($tok->text === ':') {
                if ($justClosedCallableParen) {
                    if (! $insideHeaderSubDelim) {
                        $inReturnType = true;
                    }
                    $justClosedCallableParen = false;
                    $justClosedCallableOnly = false;
                } elseif ($activeTernaryDepth > 0 && $topKind !== 'shape') {
                    if ($stack !== []) {
                        $tIdx = \count($stack) - 1;
                        $tFrame = $stack[$tIdx];
                        $tFrame['ternaryDepth']--;
                        $stack[$tIdx] = $tFrame;
                    } else {
                        $rootTernaryDepth--;
                    }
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
                $operatorContIndent = null;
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
                if ($inReturnType && $justClosedCallableParen) {
                    $justClosedCallableParen = false;
                    $justClosedCallableOnly = false;
                } else {
                    if (
                        ! $pendingClassLike
                        && $pendingDeclBlock
                        && ($inHeaderBeforeBrace || $forceSameLineBrace)
                        && $topKind !== 'paren'
                        && $topKind !== 'bracket'
                        && $topKind !== 'callable_paren'
                    ) {
                        $pendingDeclBlock = false;
                        $inHeaderBeforeBrace = false;
                        $forceSameLineBrace = false;
                        if ($topKind === null) {
                            $pendingShortNamedDecl = true;
                        }
                    }
                    $inReturnType = false;
                    $inMutates = false;
                    $justSawCaseOrDefault = false;
                }
                $atStatementStart = false;
            } elseif (! $isIdentName && strtolower($tok->text) === 'mutates') {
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

            $isCallableCastToken = $inTypeSlot
                && TphpSyntax::isCastToken($tok->id)
                && (
                    ($nextItem !== null && $nextItem['tok']->id === \T_DOUBLE_ARROW)
                    || (
                        $prev !== null
                        && (
                            isset(TphpSyntax::CALLABLE_KEYWORDS[strtolower($prev['text'])])
                            || $prev['text'] === '>'
                            || $prev['tok']->id === \T_SR
                        )
                    )
                );

            if ($isCallableCastToken) {
                $justClosedCallableParen = true;
                $justClosedCallableOnly = true;
            } elseif (
                $tok->text !== ')'
                && $tok->text !== '?'
                && ! TokenStream::isNameToken($tok)
                && ! TokenStream::isIdentifierLike($tok)
                && $tok->text !== '|'
                && $tok->text !== '&'
            ) {
                $justClosedCallableParen = false;
                $justClosedCallableOnly = false;
            }

            $lastAmpWasByRef = $currIsByRefAmp;
            $lastSignWasUnary = $currIsUnarySign;
            $lastIncDecWasPrefix = $currIncDecIsPrefix;
            $lastConditionalQuestion = $currIsCondQuestion;
            $prevWasIdentName = $isIdentName;

            if ($stack !== [] && $stack[\count($stack) - 1]['kind'] === 'type_paren') {
                $topIdx = \count($stack) - 1;
                $tFrame = $stack[$topIdx];
                if ($tok->id === \T_STRING && strtolower($tok->text) === 'is' && $tFrame['condState'] === 'none') {
                    $tFrame['condState'] = 'after_is';
                } elseif ($currIsCondQuestion || $currIsCondCoalesce) {
                    $tFrame['condState'] = 'after_q';
                } elseif ($currIsCondColon) {
                    $tFrame['condState'] = 'none';
                }
                $stack[$topIdx] = $tFrame;
            }

            $prev2 = $prev;
            $prev = $currIsCondCoalesce
                ? [
                    'tok' => new PhpToken(\ord('?'), '?', $tok->line, $tok->pos + 1),
                    'rawIdx' => $item['rawIdx'],
                    'text' => '?',
                    'newlinesBefore' => 0,
                    'spaceBefore' => true,
                    'isPipe' => false,
                ]
                : $item;
            $prevSig = $prev;
        }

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
        bool $inDeclare,
        bool $inMutates,
        int $ternaryDepth,
        bool $pendingNamedCallable,
        bool $pendingClosureOrFn,
        bool $pendingImport,
        ?string $topKind,
        bool $prevAmpWasByRef,
        bool $prevSignWasUnary,
        bool $prevIncDecWasPrefix,
        bool $currIsCondQuestion = false,
        bool $currIsCondColon = false,
        bool $prevCondQuestion = false,
        bool $prevWasIdentName = false,
        bool $justClosedCallableParen = false,
        ?FormatOptions $options = null,
    ): bool {
        $options ??= new FormatOptions();
        $pText = $prev['text'];
        $cText = $curr['text'];
        $pId = $prev['tok']->id;
        $cId = $curr['tok']->id;

        if ($pId === \T_OPEN_TAG) {
            return true;
        }

        if ($cId === \T_COMMENT || $cId === \T_DOC_COMMENT) {
            return $pText !== '(' && $pText !== '[';
        }

        if ($inDeclare) {
            if ($pText === '=' || $cText === '=' || $pText === '(' || $cText === ')') {
                return false;
            }
        }

        if (
            $cText === '('
            && ($pId === \T_PUBLIC || $pId === \T_PROTECTED || $pId === \T_PRIVATE)
        ) {
            return false;
        }

        if (
            $cText === ','
            || $cText === ';'
            || $cId === \T_OBJECT_OPERATOR
            || $cId === \T_NULLSAFE_OBJECT_OPERATOR
            || $cId === \T_DOUBLE_COLON
            || $cId === \T_NS_SEPARATOR
            || $cText === ')'
            || $cText === ']'
        ) {
            return false;
        }

        if (
            $pText === '('
            || $pText === '['
            || $pId === \T_ATTRIBUTE
            || $pId === \T_OBJECT_OPERATOR
            || $pId === \T_NULLSAFE_OBJECT_OPERATOR
            || $pId === \T_DOUBLE_COLON
            || $pId === \T_NS_SEPARATOR
            || $pText === '~'
            || $pText === '@'
            || $pId === \T_ELLIPSIS
        ) {
            return false;
        }

        if ($pText === '!') {
            return $options->notOperatorSpace;
        }

        if ($currIsPipe || $prev['isPipe']) {
            return true;
        }

        if ($isShapeOpen) {
            return false;
        }
        if ($topKind === 'shape' && ($pText === '{' || $cText === '}')) {
            return false;
        }
        if ($topKind === 'import_brace' && ($pText === '{' || $cText === '}')) {
            return false;
        }

        if ($pText === '{' && $cText === '}') {
            return false;
        }

        if ($isOpeningGeneric) {
            return strtolower($pText) === 'mutates'
                || $pText === '='
                || $pText === '?'
                || $pText === ':'
                || $pText === ','
                || $pId === \T_RETURN
                || $pId === \T_DOUBLE_ARROW
                || $pId === \T_COALESCE;
        }
        if ($pText === '<' && $inGeneric) {
            return false;
        }
        if ($isClosingGeneric) {
            return false;
        }
        if (($pText === '>' || $pId === \T_SR) && ($topKind !== 'block' && $topKind !== 'classlike' && $topKind !== 'hook')) {
            if (
                $cText === '('
                || $cText === '['
                || $cText === '>'
                || $cId === \T_SR
                || $cText === '|'
                || $cText === '&'
                || isset(TphpSyntax::CAST_TOKENS[$cId])
            ) {
                return false;
            }
        }

        if ($cText === '{') {
            return ! $pendingImport || $pText === 'type';
        }

        if (($pText === '-' || $pText === '+') && $prevSignWasUnary) {
            return false;
        }

        if ($pId === \T_INC || $pId === \T_DEC) {
            return ! $prevIncDecWasPrefix;
        }

        if ($cId === \T_INC || $cId === \T_DEC) {
            return ! self::canEndValueExpr($prev);
        }

        if ($cText === '(') {
            if ($prevWasIdentName) {
                return false;
            }
            if ($pendingClosureOrFn && ($pId === \T_FUNCTION || ($options->shortClosureSpace && $pId === \T_FN))) {
                return true;
            }
            if (isset(self::SPACE_BEFORE_PAREN_KEYWORDS[$pId])) {
                return true;
            }
            if (
                $pText === '='
                || $pText === ','
                || $pText === ':'
                || ($pText === '?' && (! $inTypeSlot || $prevCondQuestion))
                || $pText === '&&'
                || $pText === '||'
                || $pText === '??'
                || $pId === \T_DOUBLE_ARROW
                || $pText === '=>'
                || $pText === '|'
                || $pText === '&'
                || $pText === '+'
                || $pText === '-'
                || $pText === '*'
                || $pText === '/'
                || $pText === '%'
                || $pText === '.'
                || isset(self::BINARY_OPERATOR_IDS[$pId])
            ) {
                return true;
            }
            if (strtolower($pText) === 'mutates' || strtolower($pText) === 'of' || strtolower($pText) === 'as' || strtolower($pText) === 'from') {
                return true;
            }

            return false;
        }

        if ($cText === '[') {
            if (
                $pText === ')'
                || $pText === ']'
                || $pId === \T_VARIABLE
                || TokenStream::isNameToken($prev['tok'])
                || $pText === '>'
                || $pId === \T_SR
                || $pText === '}'
                || ($inTypeSlot && isset(TphpSyntax::CAST_TOKENS[$pId]))
            ) {
                return false;
            }

            return true;
        }

        if ($currIsCondQuestion || $prevCondQuestion || $currIsCondColon) {
            return true;
        }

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
            if ($cText === ':') {
                return false;
            }
            if (isset(TphpSyntax::CAST_TOKENS[$cId]) && isset(TphpSyntax::CALLABLE_KEYWORDS[strtolower($pText)])) {
                return false;
            }
            if ($cText === '-' && $pText !== ',' && $pText !== ':' && $pText !== '=' && strtolower($pText) !== 'of') {
                return false;
            }
            if ($pText === '-' && $cText !== '=') {
                return false;
            }
            if ($cText === '*' && TokenStream::isIdentifierLike($prev['tok'])) {
                return false;
            }
        }

        if ($pText === '&' && $prevAmpWasByRef && ($cId === \T_VARIABLE || $cId === \T_ELLIPSIS || $pendingNamedCallable || $pendingClosureOrFn)) {
            return false;
        }

        if (isset(TphpSyntax::CAST_TOKENS[$pId])) {
            return true;
        }

        if ($pText === '?' && $cText === ':') {
            return false;
        }

        if ($cText === ':') {
            return $ternaryDepth > 0 && $topKind !== 'shape' && ! $inMutates && ! $justClosedCallableParen;
        }
        if ($pText === ':') {
            return true;
        }

        if ($pText === '?') {
            return $ternaryDepth > 0;
        }
        if ($cText === '?') {
            if ($topKind === 'shape') {
                return false;
            }

            return true;
        }

        if ($cText === '=' || $pText === '=' || isset(self::BINARY_OPERATOR_IDS[$cId]) || isset(self::BINARY_OPERATOR_IDS[$pId])) {
            return true;
        }
        if ($cText === '<' || $pText === '<' || $cText === '>' || $pText === '>' || $cId === \T_SR || $pId === \T_SR) {
            return true;
        }
        if ($cText === '.' || $pText === '.' || $cText === '+' || $pText === '+' || $cText === '-' || $pText === '-' || $cText === '*' || $pText === '*' || $cText === '/' || $pText === '/' || $cText === '%' || $pText === '%' || $cText === '|' || $pText === '|' || $cText === '&' || $pText === '&') {
            return true;
        }

        return true;
    }

    /**
     * @param list<FmtStackFrame> $stack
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
     * @param FmtToken|null $nextItem
     */
    private static function classifyFeatureStatementStart(
        PhpToken $tok,
        ?array $nextItem,
        bool $inClasslike,
    ): ?FormatterDirective {
        foreach (FeatureRegistry::formatterHandlers() as $handler) {
            $directive = $handler->classifyStatementStart($tok, $nextItem, $inClasslike);
            if ($directive !== null) {
                return $directive;
            }
        }

        return null;
    }

    /**
     * @param FmtToken $prevItem
     * @param FmtToken $openBraceItem
     */
    private function isReturnShapeOpenAt(array $prevItem, array $openBraceItem): bool
    {
        if ($openBraceItem['spaceBefore'] || $openBraceItem['newlinesBefore'] > 0) {
            return false;
        }

        $this->lookaheadStream->seek($prevItem['rawIdx']);

        try {
            $parsed = TypeParser::parse($this->lookaheadStream, [], [], false, true, true);
        } catch (TranspileError) {
            return false;
        }

        return $parsed !== null && str_contains($parsed->phpDocType, '{');
    }

    /**
     * @param list<FmtToken> $items
     */
    private function isTypedLocalAt(array $items, int $idx): bool
    {
        $first = $items[$idx]['tok'];
        if ($first->id === \T_VARIABLE) {
            return false;
        }

        $this->lookaheadStream->seek($items[$idx]['rawIdx']);
        if (! TphpSyntax::canStartTypedLocal($this->lookaheadStream)) {
            return false;
        }

        try {
            $parsed = TypeParser::parse($this->lookaheadStream, [], [], false, false, true);
        } catch (TranspileError) {
            return false;
        }

        if ($parsed === null) {
            return false;
        }

        if (isset(TphpSyntax::CAST_TOKENS[$first->id]) && $parsed->endOffset === $first->pos + \strlen($first->text)) {
            return false;
        }

        $this->lookaheadStream->skipTrivia();
        $varTok = $this->lookaheadStream->current();
        if ($varTok === null || $varTok->id !== \T_VARIABLE || $varTok->text === '$this') {
            return false;
        }

        $this->lookaheadStream->advance();
        $this->lookaheadStream->skipTrivia();
        $afterVar = $this->lookaheadStream->currentText();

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
    ): bool {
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

        if (! $isMemberTarget && $prev['tok']->id === \T_STRING && $items[$idx]['spaceBefore']) {
            $txt = $prev['text'];
            if (strtoupper($txt) === $txt && strtolower($txt) !== $txt) {
                return false;
            }
        }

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
     * Checks whether a `{` inside a parameter list opens a PHP 8.4 promoted property hook
     * block (`{ get ... }` / `{ set ... }`) rather than a closure or match default body.
     *
     * @param list<FmtToken> $items
     */
    private static function looksLikePropertyHookBraceAhead(array $items, int $openIdx, int $count): bool
    {
        $j = $openIdx + 1;

        while ($j < $count) {
            $tok = $items[$j]['tok'];
            $txt = $items[$j]['text'];

            if ($tok->id === \T_COMMENT || $tok->id === \T_DOC_COMMENT) {
                $j++;

                continue;
            }

            if ($tok->id === \T_ATTRIBUTE) {
                $depth = 1;
                $j++;
                while ($j < $count && $depth > 0) {
                    if ($items[$j]['text'] === '[' || $items[$j]['tok']->id === \T_ATTRIBUTE) {
                        $depth++;
                    } elseif ($items[$j]['text'] === ']') {
                        $depth--;
                    }
                    $j++;
                }

                continue;
            }

            if ($tok->id === \T_FINAL || $txt === '&') {
                $j++;

                continue;
            }

            if (TokenStream::isIdentifierLike($tok)) {
                $lower = strtolower($txt);
                if ($lower === 'get' || $lower === 'set') {
                    $next = $j + 1 < $count ? $items[$j + 1] : null;

                    return $next !== null && (
                        $next['text'] === '('
                        || $next['text'] === '{'
                        || $next['text'] === ';'
                        || $next['tok']->id === \T_DOUBLE_ARROW
                    );
                }
            }

            return false;
        }

        return false;
    }

    /**
     * @param list<FmtToken> $items
     */
    private static function isSingleLineSimpleBraceAhead(array $items, int $openIdx, int $count): bool
    {
        for ($i = $openIdx + 1; $i < $count; $i++) {
            if ($items[$i]['newlinesBefore'] > 0) {
                return false;
            }
            $t = $items[$i]['text'];
            if ($t === '{') {
                return false;
            }
            if ($t === '}') {
                return true;
            }
        }

        return false;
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
     * Classifies a classlike member starting at `$idx` as `'const'`, `'property'`, or `'other'`,
     * skipping modifiers (including PHP 8.4 asymmetric visibility). Returns `'other'` for
     * methods, enum cases, trait uses, aliases, attributes, and comments.
     *
     * @param list<FmtToken> $items
     *
     * @return 'const'|'property'|'other'
     */
    private static function classifyClassMemberStart(array $items, int $idx, int $count): string
    {
        $i = $idx;
        $hasModifier = false;

        while ($i < $count) {
            $tok = $items[$i]['tok'];

            if (
                TphpSyntax::isModifierToken($tok)
                && ! (
                    $i + 2 < $count
                    && $items[$i + 1]['text'] === '-'
                    && ! $items[$i + 1]['spaceBefore']
                    && $items[$i + 1]['newlinesBefore'] === 0
                    && TokenStream::isIdentifierLike($items[$i + 2]['tok'])
                )
            ) {
                $hasModifier = true;
                $i++;

                if (
                    $i + 2 < $count
                    && $items[$i]['text'] === '('
                    && strtolower($items[$i + 1]['text']) === 'set'
                    && $items[$i + 2]['text'] === ')'
                ) {
                    $i += 3;
                }

                continue;
            }

            break;
        }

        if ($i >= $count) {
            return 'other';
        }

        $tok = $items[$i]['tok'];

        if ($tok->id === \T_CONST) {
            return 'const';
        }

        if (! $hasModifier || $tok->id === \T_FUNCTION || $tok->id === \T_FN) {
            return 'other';
        }

        if (
            isset(TphpSyntax::CLASSLIKE_TOKENS[$tok->id])
            && ! (
                $i + 2 < $count
                && $items[$i + 1]['text'] === '-'
                && ! $items[$i + 1]['spaceBefore']
                && $items[$i + 1]['newlinesBefore'] === 0
                && TokenStream::isIdentifierLike($items[$i + 2]['tok'])
            )
        ) {
            return 'other';
        }

        return 'property';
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
        while ($i < $count && TphpSyntax::isModifierToken($items[$i]['tok'])) {
            $i++;
        }
        if ($i >= $count) {
            return false;
        }

        $id = $items[$i]['tok']->id;

        return isset(TphpSyntax::CLASSLIKE_TOKENS[$id]) || $id === \T_FUNCTION;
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
     * @return list<FmtToken>|null
     */
    private static function normalizeTokens(array $rawTokens): ?array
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
                    'rawIdx' => $i,
                    'text' => $tok->text,
                    'newlinesBefore' => 0,
                    'spaceBefore' => false,
                    'isPipe' => false,
                ];
                $pendingNewlines = 0;
                $pendingSpace = false;

                continue;
            }

            if ($tok->id === \T_START_HEREDOC || $tok->text === '"' || $tok->text === '`') {
                $coalesced = self::coalesceCompositeLiteral($rawTokens, $i, $count);
                if ($coalesced === null) {
                    return null;
                }

                $items[] = [
                    'tok' => new PhpToken(\T_CONSTANT_ENCAPSED_STRING, $coalesced['text'], $tok->line, $tok->pos),
                    'rawIdx' => $i,
                    'text' => $coalesced['text'],
                    'newlinesBefore' => $pendingNewlines,
                    'spaceBefore' => $pendingSpace,
                    'isPipe' => false,
                ];
                $i = $coalesced['endIdx'];
                $pendingNewlines = $coalesced['trailingNewlines'];
                $pendingSpace = false;

                continue;
            }

            if (
                $tok->text === '|'
                && $i + 1 < $count
                && $rawTokens[$i + 1]->text === '>'
            ) {
                $items[] = [
                    'tok' => $tok,
                    'rawIdx' => $i,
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
            } elseif (isset(TphpSyntax::CAST_TOKENS[$tok->id])) {
                $text = '(' . trim(substr($text, 1, -1)) . ')';
            }

            $items[] = [
                'tok' => $tok,
                'rawIdx' => $i,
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

    /**
     * Coalesces an interpolated double-quoted string, backtick string, or heredoc/nowdoc
     * (including nested `{$...}` expressions and nested strings) into a single verbatim token.
     *
     * @param list<PhpToken> $rawTokens
     *
     * @return array{text: string, endIdx: int, trailingNewlines: int}|null
     */
    private static function coalesceCompositeLiteral(array $rawTokens, int $startIdx, int $count): ?array
    {
        $startTok = $rawTokens[$startIdx];
        $kind = match (true) {
            $startTok->id === \T_START_HEREDOC => 'heredoc',
            $startTok->text === '"' => 'dq',
            default => 'bt',
        };

        /** @var list<'heredoc'|'dq'|'bt'|'curly'> $stack */
        $stack = [$kind];
        $buf = $startTok->text;

        for ($j = $startIdx + 1; $j < $count; $j++) {
            $t = $rawTokens[$j];
            $buf .= $t->text;
            $top = $stack[\count($stack) - 1];

            if ($t->id === \T_START_HEREDOC) {
                $stack[] = 'heredoc';
            } elseif ($t->id === \T_END_HEREDOC) {
                if ($top === 'heredoc') {
                    array_pop($stack);
                }
            } elseif ($t->text === '"') {
                if ($top === 'dq') {
                    array_pop($stack);
                } else {
                    $stack[] = 'dq';
                }
            } elseif ($t->text === '`') {
                if ($top === 'bt') {
                    array_pop($stack);
                } else {
                    $stack[] = 'bt';
                }
            } elseif ($t->id === \T_CURLY_OPEN || $t->id === \T_DOLLAR_OPEN_CURLY_BRACES) {
                $stack[] = 'curly';
            } elseif ($top === 'curly' && $t->text === '{') {
                $stack[] = 'curly';
            } elseif ($top === 'curly' && $t->text === '}') {
                array_pop($stack);
            }

            if ($stack === []) {
                $trailingNewlines = 0;
                if ($t->id === \T_END_HEREDOC && (str_ends_with($buf, "\n") || str_ends_with($buf, "\r"))) {
                    $trailingNewlines = substr_count($t->text, "\n");
                    $buf = rtrim($buf, "\r\n");
                }

                return [
                    'text' => $buf,
                    'endIdx' => $j,
                    'trailingNewlines' => $trailingNewlines,
                ];
            }
        }

        return null;
    }

    /**
     * @param FmtToken|null $item
     */
    private static function canEndValueExpr(?array $item): bool
    {
        if ($item === null) {
            return false;
        }

        $id = $item['tok']->id;
        if (isset(self::VALUE_ENDING_TOKENS[$id])) {
            return true;
        }

        if (\defined('T_PROPERTY_C') && $id === \constant('T_PROPERTY_C')) {
            return true;
        }

        return $item['text'] === ')' || $item['text'] === ']';
    }

    /**
     * @param FmtToken|null $prevSig
     * @param FmtToken $curr
     */
    private static function isOperatorContinuationLine(
        ?array $prevSig,
        array $curr,
        bool $inTypeSlot,
        bool $inPropertyType,
        bool $inReturnType,
        bool $inAliasRhs,
        bool $inMutates,
        bool $isOpeningGeneric,
        bool $isClosingGeneric,
        bool $justClosedCallableParen,
        bool $currIsCondQuestion,
        bool $currIsCondColon,
        int $activeTernaryDepth,
        ?string $topKind,
        bool $topMultiline,
    ): bool {
        if (
            $prevSig === null
            || $prevSig['text'] === ';'
            || $prevSig['text'] === '{'
            || $prevSig['tok']->id === \T_OPEN_TAG
        ) {
            return false;
        }

        $text = $curr['text'];
        $id = $curr['tok']->id;
        $prevText = $prevSig['text'];
        $prevId = $prevSig['tok']->id;

        if ($text === '?') {
            if ($currIsCondQuestion) {
                return true;
            }

            if (
                $inTypeSlot
                || $inPropertyType
                || $inReturnType
                || $inAliasRhs
                || $topKind === 'shape'
                || $justClosedCallableParen
            ) {
                return false;
            }

            return $prevText !== '('
                && $prevText !== '['
                && $prevText !== ','
                && $prevText !== '='
                && $prevText !== '?'
                && $prevText !== ':'
                && $prevId !== \T_DOUBLE_ARROW;
        }

        if ($text === ':') {
            return $currIsCondColon
                || ($activeTernaryDepth > 0 && $topKind !== 'shape' && ! $inMutates && ! $justClosedCallableParen);
        }

        if ($id === \T_COALESCE) {
            return true;
        }

        if (
            $id === \T_BOOLEAN_AND
            || $id === \T_BOOLEAN_OR
            || $id === \T_LOGICAL_AND
            || $id === \T_LOGICAL_OR
            || $id === \T_LOGICAL_XOR
        ) {
            // PER-CS 3.1 §5.1: inside multiline `if (\n $a\n && $b\n )`, align && / || with $a.
            return ! ($topKind === 'paren' && $topMultiline);
        }

        if ($inTypeSlot || $isOpeningGeneric || $isClosingGeneric) {
            return false;
        }

        if (
            $text === '.'
            || $text === '*'
            || $text === '/'
            || $text === '%'
            || $text === '^'
            || $id === \T_POW
            || $id === \T_INSTANCEOF
            || $id === \T_IS_EQUAL
            || $id === \T_IS_IDENTICAL
            || $id === \T_IS_NOT_EQUAL
            || $id === \T_IS_NOT_IDENTICAL
            || $id === \T_SPACESHIP
            || $id === \T_IS_SMALLER_OR_EQUAL
            || $id === \T_IS_GREATER_OR_EQUAL
            || $id === \T_SL
            || $id === \T_SR
        ) {
            return true;
        }

        if (
            $text === '+'
            || $text === '-'
            || $text === '<'
            || $text === '>'
            || $text === '|'
            || $text === '&'
        ) {
            return self::canEndValueExpr($prevSig);
        }

        return false;
    }

    /**
     * @param list<FmtToken> $items
     *
     * @return FmtToken|null
     */
    private static function peekNextNonComment(array $items, int $from, int $count): ?array
    {
        for ($j = $from; $j < $count; $j++) {
            $id = $items[$j]['tok']->id;
            if ($id !== \T_COMMENT && $id !== \T_DOC_COMMENT) {
                return $items[$j];
            }
        }

        return null;
    }

    private static function formatDocComment(string $comment, string $indentStr, bool $alwaysMultiline): string
    {
        if (
            $alwaysMultiline
            && ! str_contains($comment, "\n")
            && str_starts_with($comment, '/**')
            && str_ends_with($comment, '*/')
            && \strlen($comment) >= 5
        ) {
            $inner = trim(substr($comment, 3, -2));
            if ($inner !== '') {
                return $indentStr . "/**\n"
                    . $indentStr . ' * ' . $inner . "\n"
                    . $indentStr . ' */';
            }
        }

        return self::reindentBlockComment($comment, $indentStr);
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
                'end' => ['line' => $origEnd, 'character' => Utf16::length($origLines[$origEnd])],
            ],
            'newText' => implode("\n", $newLines),
        ];
    }
}
